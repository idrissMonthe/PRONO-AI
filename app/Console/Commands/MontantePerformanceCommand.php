<?php

namespace App\Console\Commands;

use App\Services\Montante\MontanteTicketService;
use Illuminate\Console\Command;

class MontantePerformanceCommand extends Command
{
    protected $signature = 'oracle:montante-performance';

    protected $description = 'Règle les coupons Montante terminés et mesure chaque palier (strict, élargi, repli).';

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

        return self::SUCCESS;
    }
}
