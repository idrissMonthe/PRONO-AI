<?php

namespace App\Console\Commands;

use App\Services\Montante\MontanteTicketService;
use Illuminate\Console\Command;

class MontantePerformanceCommand extends Command
{
    protected $signature = 'oracle:montante-performance';

    protected $description = 'Règle les coupons Montante terminés, dit s’ils ont gagné ou perdu, et mesure chaque palier (strict, élargi, repli).';

    public function handle(MontanteTicketService $service): int
    {
        $this->info($service->settlePending().' coupon(s) Montante réglé(s).');

        $rows = $service->performanceByTier()
            ->map(fn (array $row): array => [
                $row['tier'],
                $row['coupons'],
                $row['settled'],
                $row['won'],
                $row['lost'],
                $row['void'],
                $row['pending'],
                $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—',
                $row['average_odds'] !== null ? number_format((float) $row['average_odds'], 2, ',', ' ') : '—',
                $row['profit_per_unit'] !== null
                    ? ($row['profit_per_unit'] > 0 ? '+' : '').number_format($row['profit_per_unit'], 3, ',', ' ')
                    : '—',
            ])
            ->values()
            ->all();

        if ($rows === []) {
            $this->line('Aucun coupon Montante enregistré pour le moment.');

            return self::SUCCESS;
        }

        $this->table(
            ['Palier', 'Coupons', 'Réglés', 'Gagnés', 'Perdus', 'Remboursés', 'En attente', 'Taux', 'Cote moyenne', 'Profit/unité'],
            $rows
        );

        $recent = $service->recentTickets(10)
            ->map(fn (array $ticket): array => [
                '#'.$ticket['id'].($ticket['is_daily'] ? ' (jour)' : ''),
                $ticket['date'],
                $ticket['tier_label'],
                number_format($ticket['odds'], 2, ',', ' '),
                $ticket['status_label'],
                $ticket['profit_units'] !== null
                    ? ($ticket['profit_units'] > 0 ? '+' : '').number_format($ticket['profit_units'], 3, ',', ' ')
                    : '—',
            ])
            ->all();

        if ($recent !== []) {
            $this->newLine();
            $this->table(['Coupon', 'Date', 'Palier', 'Cote', 'Verdict', 'Profit/unité'], $recent);
        }

        $calibration = $service->legCalibration();
        if ($calibration !== []) {
            $this->newLine();
            $this->line('Apprentissage par famille de marché (jambes réglées) :');
            $this->table(
                ['Famille', 'Jambes', 'Gagnées', 'Perdues', 'Taux', 'Prob. annoncée', 'Facteur'],
                collect($calibration)->map(fn (array $row, string $family): array => [
                    $family,
                    $row['n'],
                    $row['won'],
                    $row['lost'],
                    $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—',
                    $row['mean_probability'] !== null ? number_format($row['mean_probability'] * 100, 1, ',', ' ').' %' : '—',
                    number_format($row['factor'], 3, ',', ' '),
                ])->values()->all()
            );
        }

        return self::SUCCESS;
    }
}
