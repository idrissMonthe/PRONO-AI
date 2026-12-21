<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use App\Models\League;
use App\Models\ScoreSourceStatus;
use App\Models\Season;
use App\Models\Team;
use App\Services\FootballData\ScoreSourceStatusService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScoreSourceDiagnosticTest extends TestCase
{
    use RefreshDatabase;

    public function test_diagnostic_center_shows_source_and_espn_fallback_per_competition(): void
    {
        config()->set('services.football_data.competitions', ['PL', 'EL']);
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.leagues', [
            'PL' => 'eng.1',
            'OF-NL1' => 'ned.1',
            'EL' => 'uefa.europa',
        ]);
        League::create(['code' => 'PL', 'name' => 'Premier League', 'country' => 'England', 'tier' => '1', 'is_active' => true]);

        $service = app(ScoreSourceStatusService::class);
        $service->markRun(true, ['PL'], ['PL', 'EL'], ['PL', 'OF-NL1', 'EL']);
        $service->recordScores('PL', ScoreSourceStatusService::SOURCE_FOOTBALL_DATA, 2);
        $service->recordScores('OF-NL1', ScoreSourceStatusService::SOURCE_ESPN, 1, 'Eredivisie');

        $response = $this->get('/settings')
            ->assertOk()
            ->assertSee('Source des derniers scores par compétition')
            ->assertSee('Premier League')
            ->assertSee('Dernier score : football-data.org')
            ->assertSee('Dernier score : ESPN')
            ->assertSee('Repli ESPN : Actif — compétition hors abonnement');

        $rows = collect($response->viewData('scoreSources'))->keyBy('code');

        $this->assertSame('football-data.org', $rows['PL']['primary_label']);
        $this->assertSame('football-data.org', $rows['PL']['last_source']);
        $this->assertFalse($rows['PL']['fallback_active']);

        $this->assertSame('ESPN', $rows['OF-NL1']['last_source']);
        $this->assertTrue($rows['OF-NL1']['fallback_active']);
        $this->assertSame('Actif — hors football-data.org', $rows['OF-NL1']['fallback_label']);
        $this->assertSame('Eredivisie', $rows['OF-NL1']['name']);

        $this->assertTrue($rows['EL']['fallback_active']);
        $this->assertSame('Actif — compétition hors abonnement', $rows['EL']['fallback_label']);
        $this->assertSame('football-data.org (hors abonnement)', $rows['EL']['primary_label']);
    }

    public function test_espn_fallback_is_marked_inactive_when_the_primary_source_covers_the_competition_again(): void
    {
        config()->set('services.football_data.competitions', ['PL']);
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.leagues', ['PL' => 'eng.1']);

        $service = app(ScoreSourceStatusService::class);
        $service->markRun(false, [], ['PL'], ['PL'], 'football-data.org indisponible');
        $service->recordScores('PL', ScoreSourceStatusService::SOURCE_ESPN, 1);

        $row = collect($service->diagnostics())->firstWhere('code', 'PL');
        $this->assertTrue($row['fallback_active']);
        $this->assertSame('Actif — football-data.org indisponible', $row['fallback_label']);

        $service->markRun(true, ['PL'], ['PL'], ['PL']);
        $row = collect($service->diagnostics())->firstWhere('code', 'PL');
        $this->assertFalse($row['fallback_active']);
        $this->assertSame('ESPN', $row['last_source']);
        $this->assertSame('football-data.org', $row['primary_label']);
        $this->assertSame('Inactif — source principale utilisée', $row['fallback_label']);
    }

    public function test_initial_backfill_fills_known_sources_without_inventing_or_overwriting(): void
    {
        config()->set('services.football_data.competitions', ['PL', 'EL']);
        config()->set('services.espn_live.enabled', true);
        config()->set('services.espn_live.leagues', [
            'PL' => 'eng.1',
            'EL' => 'uefa.europa',
            'ELC' => 'eng.2',
            'UECL' => 'uefa.europa.conf',
            'OF-BE1' => 'bel.1',
        ]);

        $leagues = [];
        foreach (['PL' => 'Premier League', 'EL' => 'Europa League', 'ELC' => 'Championship', 'UECL' => 'Conference League', 'OF-BE1' => 'Pro League'] as $code => $name) {
            $leagues[$code] = League::create([
                'code' => $code,
                'name' => $name,
                'country' => 'Europe',
                'tier' => '1',
                'is_active' => true,
            ]);
        }

        $home = Team::create(['name' => 'Home FC', 'short_name' => 'Home', 'country' => 'Europe']);
        $away = Team::create(['name' => 'Away FC', 'short_name' => 'Away', 'country' => 'Europe']);
        $matches = [];
        $makeMatch = function (string $leagueCode, string $source, string $date, ?int $homeScore = 2) use ($leagues, $home, $away, &$matches): FootballMatch {
            $season = Season::firstOrCreate(
                ['league_id' => $leagues[$leagueCode]->id, 'name' => '2026-2027'],
                ['year_start' => 2026, 'year_end' => 2027, 'is_current' => true]
            );

            return $matches[] = FootballMatch::create([
                'external_id' => $source.':'.$leagueCode.':'.count($matches),
                'data_source' => $source,
                'league_id' => $leagues[$leagueCode]->id,
                'season_id' => $season->id,
                'home_team_id' => $home->id,
                'away_team_id' => $away->id,
                'match_date_utc' => Carbon::parse($date, 'UTC'),
                'status' => 'FINISHED',
                'home_score' => $homeScore,
                'away_score' => 1,
            ]);
        };

        $makeMatch('PL', 'football-data.org', '2026-12-13 15:00:00');
        $makeMatch('PL', 'football-data.org', '2026-12-13 17:00:00');
        $makeMatch('ELC', 'espn', '2026-12-19 15:00:00');
        $makeMatch('UECL', 'the-odds-api', '2026-12-17 20:00:00');
        $makeMatch('OF-BE1', 'football-data-uk', '2026-12-20 17:00:00');

        $service = app(ScoreSourceStatusService::class);
        $service->markRun(true, ['PL', 'EL'], ['PL', 'EL'], ['PL', 'EL', 'ELC', 'UECL', 'OF-BE1']);
        $service->recordScores('OF-BE1', ScoreSourceStatusService::SOURCE_ESPN, 1);

        $this->assertSame(2, $service->backfillFromFinishedMatches());
        $this->assertSame(0, $service->backfillFromFinishedMatches());

        $pl = ScoreSourceStatus::where('league_code', 'PL')->firstOrFail();
        $this->assertSame('football-data.org', $pl->last_score_source);
        $this->assertSame(2, $pl->last_score_count);
        $this->assertSame('2026-12-13 17:00:00', $pl->last_score_at_utc->format('Y-m-d H:i:s'));

        $elc = ScoreSourceStatus::where('league_code', 'ELC')->firstOrFail();
        $this->assertSame('ESPN', $elc->last_score_source);
        $this->assertSame(1, $elc->last_score_count);

        $uecl = ScoreSourceStatus::where('league_code', 'UECL')->firstOrFail();
        $this->assertNull($uecl->last_score_source);
        $this->assertSame(0, $uecl->last_score_count);

        $el = ScoreSourceStatus::where('league_code', 'EL')->firstOrFail();
        $this->assertNull($el->last_score_source);

        $belgium = ScoreSourceStatus::where('league_code', 'OF-BE1')->firstOrFail();
        $this->assertSame('ESPN', $belgium->last_score_source);

        $rows = collect($service->diagnostics())->keyBy('code');
        $this->assertTrue($rows['UECL']['has_finished_matches']);
        $this->assertFalse($rows['EL']['has_finished_matches']);

        $this->get('/settings')
            ->assertOk()
            ->assertSee('Dernier score : football-data.org (2 matchs)')
            ->assertSee('Dernier score : ESPN')
            ->assertSee('Dernier score : source inconnue');
    }
}
