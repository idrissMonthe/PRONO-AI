<?php

namespace App\Console\Commands;

use App\Services\Parlay\ParlaySettlementService;
use Illuminate\Console\Command;

class SettleParlaysCommand extends Command
{
    protected $signature = 'oracle:settle-parlays';

    protected $description = 'Règle les combinés dont tous les matchs sont terminés (WON, LOST ou VOID).';

    public function handle(ParlaySettlementService $service): int
    {
        $counts = $service->settleFinishedParlays();

        $this->info("{$counts['settled']} combiné(s) réglé(s) : {$counts['won']} gagné(s), {$counts['lost']} perdu(s), {$counts['void']} remboursé(s).");
        $this->line("{$counts['waiting']} combiné(s) encore en attente.");

        return self::SUCCESS;
    }
}
