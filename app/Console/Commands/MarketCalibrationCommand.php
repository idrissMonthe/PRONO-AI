<?php

namespace App\Console\Commands;

use App\Services\Prediction\MarketCalibrationService;
use Illuminate\Console\Command;

/**
 * Affiche la mesure réelle par marché et ce qu'elle change.
 *
 * Les lignes viennent des pronostics publiés puis réglés. Aucun chiffre n'est
 * recalculé : le taux est celui des résultats en base.
 */
class MarketCalibrationCommand extends Command
{
    protected $signature = 'oracle:market-calibration';

    protected $description = 'Montre le taux de réussite réel par marché, la correction de probabilité et la calibration envoyée au moteur';

    public function handle(MarketCalibrationService $calibration): int
    {
        $stats = $calibration->stats();
        if ($stats === []) {
            $this->warn('Aucun pronostic publié réglé : aucune mesure disponible.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($stats as $market => $row) {
            $factor = $calibration->factor($market);
            $rows[] = [
                $market,
                (int) $row['n'],
                (int) $row['won'],
                $row['hit_rate'] !== null ? number_format(100 * $row['hit_rate'], 1, ',', ' ').' %' : '—',
                $row['mean_probability'] !== null ? number_format(100 * $row['mean_probability'], 1, ',', ' ').' %' : '—',
                $row['gap'] !== null ? sprintf('%+.1f pts', 100 * $row['gap']) : '—',
                number_format(100 * (float) $row['calibration'], 1, ',', ' ').' %',
                $factor === 1.0 ? '—' : sprintf('×%.3f', $factor),
            ];
        }

        $this->table(
            ['Marché', 'Réglés', 'Réussis', 'Taux', 'Annoncé', 'Écart', 'Taux lissé', 'Correction'],
            $rows,
        );

        $loss = $calibration->walkForwardLogLoss();
        $this->line(sprintf(
            'Correction mesurée sur %d pronostics déjà mesurés : %.5f brut → %.5f corrigé.',
            $loss['raw_on_adapted']['n'],
            (float) ($loss['raw_on_adapted']['log_loss'] ?? 0.0),
            (float) ($loss['adapted']['log_loss'] ?? 0.0),
        ));
        $this->line(sprintf(
            'Tous les pronostics publiés : %.5f brut sur %d.',
            (float) ($loss['raw']['log_loss'] ?? 0.0),
            $loss['raw']['n'],
        ));

        $payload = $calibration->calibrationForPayload();
        $this->line('Taux envoyés au moteur : '.(count($payload)).' marché(s) avec au moins '.(MarketCalibrationService::MIN_SAMPLE_FOR_PAYLOAD).' pronostics.');

        $active = $calibration->activeOneN2Calibration();
        if ($active === null) {
            $this->line('Calibration 1N2 : aucune candidate gagnante. Le modèle servi reste inchangé.');
        } else {
            $this->info("Calibration 1N2 active : {$active['version']}.");
        }

        $adjustments = $calibration->adjustments();
        if ($adjustments !== []) {
            $this->line('Marchés corrigés : '.implode(', ', array_keys($adjustments)).'. Aucun pronostic retiré.');
        }

        return self::SUCCESS;
    }
}
