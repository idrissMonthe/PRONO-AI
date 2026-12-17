<?php

namespace Tests\Feature;

use App\Models\FootballMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EspnCupImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_espn_cup_fixtures_are_imported_with_known_team_aliases(): void
    {
        Http::fake([
            'site.api.espn.com/*dates=20261217*' => Http::response([
                'events' => [
                    [
                        'id' => '401931828',
                        'date' => '2026-12-17T19:00Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'season' => ['slug' => '2026-27'],
                        'competitions' => [[
                            'notes' => [['headline' => '5th-round']],
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Uniao Leiria']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'FC Porto']],
                            ],
                        ]],
                    ],
                    [
                        'id' => '401931829',
                        'date' => '2026-12-17T20:45Z',
                        'status' => ['type' => ['state' => 'pre', 'description' => 'Scheduled']],
                        'competitions' => [[
                            'notes' => [['headline' => '5th-round']],
                            'competitors' => [
                                ['homeAway' => 'home', 'score' => null, 'team' => ['displayName' => 'Benfica']],
                                ['homeAway' => 'away', 'score' => null, 'team' => ['displayName' => 'Tondela']],
                            ],
                        ]],
                    ],
                ],
            ]),
            'site.api.espn.com/*' => Http::response(['events' => []]),
        ]);

        $this->artisan('oracle:import-espn-cups', [
            '--cup' => ['TDP'],
            '--date-from' => '2026-12-17',
            '--date-to' => '2026-12-17',
        ])->assertSuccessful();

        $matches = FootballMatch::with(['homeTeam', 'awayTeam', 'league'])
            ->whereHas('league', fn ($query) => $query->where('code', 'TDP'))
            ->orderBy('match_date_utc')
            ->get();

        $this->assertCount(2, $matches);
        $this->assertSame('espn', $matches[0]->data_source);
        $this->assertSame('SCHEDULED', $matches[0]->status);
        $this->assertSame('Uniao Leiria', $matches[0]->homeTeam->name);
        $this->assertSame('FC Porto', $matches[0]->awayTeam->name);
        // Alias ESPN « Benfica » -> équipe connue qui porte l'historique.
        $this->assertSame('Sport Lisboa e Benfica', $matches[1]->homeTeam->name);
        $this->assertSame('CD Tondela', $matches[1]->awayTeam->name);
        $this->assertSame('2026-12-17 20:45:00', $matches[1]->match_date_utc->format('Y-m-d H:i:s'));
    }
}
