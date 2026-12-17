<?php

namespace App\Console\Commands;

use App\Services\Montante\MontanteProposalService;
use App\Services\Montante\MontanteTicketService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class ProposeMontanteCommand extends Command
{
    protected $signature = 'oracle:montante-propose
                            {--date= : Date cible au format Y-m-d (Africa/Douala). Défaut : aujourd\'hui.}';

    protected $description = 'Propose et enregistre le coupon Montante du jour (un seul coupon officiel par date).';

    public function handle(MontanteProposalService $proposals, MontanteTicketService $tickets): int
    {
        $tz = 'Africa/Douala';

        try {
            $date = $this->option('date')
                ? Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), $tz)->startOfDay()
                : Carbon::now($tz)->startOfDay();
        } catch (Throwable) {
            $this->error('Format de date invalide. Attendu : Y-m-d');

            return self::FAILURE;
        }

        $existing = $tickets->dailyFor($date);
        if ($existing !== null) {
            $this->info("Coupon Montante du {$date->toDateString()} déjà proposé (palier {$existing->tierLabel()}, statut {$existing->statusLabel()}).");

            return self::SUCCESS;
        }

        $result = $proposals->propose($date);
        if ($result['ticket'] === null || $result['tier_key'] === null) {
            $this->warn("Aucun coupon Montante possible pour le {$date->toDateString()} : pas assez de sélections avec cote bookmaker récente.");

            return self::SUCCESS;
        }

        $signature = $proposals->ticketSignature($result['ticket']['selections']);
        $ticket = $tickets->record($date, $result['ticket'], $result['tier_key'], $signature, true);

        $this->info("Coupon Montante du {$date->toDateString()} enregistré (#{$ticket->id}, palier {$ticket->tierLabel()}).");
        $this->table(
            ['Match', 'Sélection', 'Cote', 'Probabilité'],
            collect($result['ticket']['selections'])->map(fn (array $selection): array => [
                $selection['match_label'] ?? 'Match',
                $selection['selection_label'] ?? ($selection['selection'] ?? ''),
                number_format((float) ($selection['odds'] ?? 0), 2, ',', ' '),
                number_format((float) ($selection['model_prob'] ?? 0) * 100, 1, ',', ' ').' %',
            ])->all()
        );
        $this->line('Cote totale : '.number_format((float) $result['ticket']['combined_odds'], 2, ',', ' ')
            .' · probabilité : '.number_format((float) $result['ticket']['combined_probability'] * 100, 1, ',', ' ').' %'
            .($result['off_published'] ? ' · sélections hors pronostic publié' : ''));

        return self::SUCCESS;
    }
}
