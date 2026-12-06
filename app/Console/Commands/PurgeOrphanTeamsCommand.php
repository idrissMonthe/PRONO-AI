<?php

namespace App\Console\Commands;

use App\Models\League;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PurgeOrphanTeamsCommand extends Command
{
    protected $signature = 'oracle:purge-orphan-teams
                            {--league=FAC : Code de la ligue à nettoyer}
                            {--dry-run : Affiche ce qui serait supprimé sans écrire en base}';

    protected $description = 'Supprime les équipes orphelines (aucun match) d’une ligue, leurs alias et leurs correspondances fournisseur.';

    public function handle(): int
    {
        $code = strtoupper(trim((string) $this->option('league')));
        $league = League::where('code', $code)->first();

        if (! $league) {
            $this->error("Ligue introuvable : {$code}.");

            return self::FAILURE;
        }

        $teams = DB::table('teams')->where('league_id', $league->id)->orderBy('name')->get(['id', 'name']);
        if ($teams->isEmpty()) {
            $this->info("Aucune équipe dans la ligue {$code}.");

            return self::SUCCESS;
        }

        $ids = $teams->pluck('id')->all();
        $referenced = $this->referencedTeamIds($ids);
        $orphans = $teams->reject(fn ($team): bool => isset($referenced[$team->id]))->values();

        if ($orphans->isEmpty()) {
            $this->info("Aucune équipe orpheline dans la ligue {$code} (".count($ids).' équipe(s) vérifiée(s)).');

            return self::SUCCESS;
        }

        $orphanIds = $orphans->pluck('id')->all();
        $aliases = DB::table('team_aliases')->whereIn('team_id', $orphanIds)->count();
        $maps = DB::table('provider_entity_maps')->where('entity_type', 'team')->whereIn('internal_id', $orphanIds)->count();

        $this->table(
            ['ID', 'Équipe', 'Alias'],
            $orphans->map(fn ($team): array => [
                $team->id,
                $team->name,
                DB::table('team_aliases')->where('team_id', $team->id)->pluck('alias')->implode('; ') ?: '—',
            ])->all()
        );

        $this->line(count($orphans)." équipe(s) orpheline(s), {$aliases} alias, {$maps} correspondance(s) fournisseur.");

        if ((bool) $this->option('dry-run')) {
            $this->warn('DRY-RUN : aucune écriture en base.');

            return self::SUCCESS;
        }

        try {
            $deleted = DB::transaction(function () use ($orphanIds): array {
                // Contrôle final : un match créé entre-temps annule tout le lot.
                $stillReferenced = $this->referencedTeamIds($orphanIds);
                if ($stillReferenced !== []) {
                    throw new RuntimeException('Annulation : '.count($stillReferenced).' équipe(s) sont désormais référencées par un match.');
                }

                $aliasesDeleted = DB::table('team_aliases')->whereIn('team_id', $orphanIds)->delete();
                $mapsDeleted = DB::table('provider_entity_maps')->where('entity_type', 'team')->whereIn('internal_id', $orphanIds)->delete();
                $teamsDeleted = DB::table('teams')->whereIn('id', $orphanIds)->delete();

                return [$teamsDeleted, $aliasesDeleted, $mapsDeleted];
            });
        } catch (Throwable $exception) {
            $this->error('Nettoyage annulé : '.$exception->getMessage());

            return self::FAILURE;
        }

        [$teamsDeleted, $aliasesDeleted, $mapsDeleted] = $deleted;
        $this->info("Supprimé : {$teamsDeleted} équipe(s), {$aliasesDeleted} alias, {$mapsDeleted} correspondance(s) fournisseur.");

        return self::SUCCESS;
    }

    /**
     * Identifiants d'équipes encore utilisées par un match ou une statistique.
     *
     * @param  array<int, int>  $ids
     * @return array<int, true>
     */
    private function referencedTeamIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $referenced = DB::table('matches')
            ->whereIn('home_team_id', $ids)
            ->pluck('home_team_id')
            ->merge(DB::table('matches')->whereIn('away_team_id', $ids)->pluck('away_team_id'))
            ->unique()
            ->flip()
            ->all();

        foreach (['team_match_stats', 'player_match_stats'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            foreach (DB::table($table)->whereIn('team_id', $ids)->pluck('team_id')->unique() as $teamId) {
                $referenced[(int) $teamId] = true;
            }
        }

        return $referenced;
    }
}
