<?php

namespace App\Http\Controllers;

use App\Services\Montante\MontanteProposalService;
use App\Services\Montante\MontanteTicketService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class MontanteController extends Controller
{
    private const TIMEZONE = 'Africa/Douala';

    public function index(
        Request $request,
        MontanteProposalService $proposalService,
        MontanteTicketService $ticketService
    ) {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $date = Carbon::parse($request->get('date', $today->toDateString()), self::TIMEZONE)->startOfDay();
        abort_unless($date->isSameDay($today) || $date->isSameDay($tomorrow), 404);

        $sessionKey = 'montante.excluded.'.$date->toDateString();
        $excluded = $request->session()->get($sessionKey, []);

        $best = null;
        $tierKey = null;
        $signature = null;
        $eligibleLegs = 0;
        $alternativesExhausted = false;
        $offPublished = false;
        $isDaily = false;

        // Le coupon officiel de la journée est servi tel qu'il a été proposé
        // le matin, même si certains de ses matchs ont déjà commencé. Sans
        // coupon enregistré, ou après « Régénérer », la recherche est relancée.
        if ($excluded === []) {
            $daily = $ticketService->dailyFor($date);
            if ($daily !== null) {
                $best = [
                    'selections' => $daily->selections_json ?? [],
                    'combined_odds' => (float) $daily->combined_odds,
                    'combined_probability' => (float) $daily->combined_probability,
                ];
                $tierKey = $daily->tier;
                $signature = $daily->signature;
                $isDaily = true;
                $eligibleLegs = count($best['selections']);
            }
        }

        if ($best === null) {
            $result = $proposalService->propose($date, $excluded);
            $best = $result['ticket'];
            $tierKey = $result['tier_key'];
            $eligibleLegs = $result['eligible_legs'];
            $alternativesExhausted = $result['alternatives_exhausted'];
            $offPublished = $result['off_published'];

            if ($best !== null && $tierKey !== null) {
                $signature = $proposalService->ticketSignature($best['selections']);
                // La première proposition d'une journée (ou la proposition
                // automatique) devient le coupon du jour ; les régénérations
                // restent des alternatives mesurées.
                $ticketService->record(
                    $date,
                    $best,
                    $tierKey,
                    $signature,
                    $excluded === [] && ! $alternativesExhausted
                );
                $isDaily = $excluded === [] && ! $alternativesExhausted;
            }
        }

        return view('montante.index', [
            'date' => $date,
            'today' => $today,
            'tomorrow' => $tomorrow,
            'ticket' => $best,
            'ticketSignature' => $signature,
            'eligibleLegs' => $eligibleLegs,
            'tier' => $tierKey !== null ? MontanteProposalService::TIERS[$tierKey] : null,
            'tierKey' => $tierKey,
            'tierIsStrict' => $tierKey === 'strict',
            'alternativesExhausted' => $alternativesExhausted,
            'offPublished' => $offPublished,
            'isDaily' => $isDaily,
            // Mesure réelle des coupons déjà réglés, pour lire le résultat
            // de chaque palier sans passer par la commande.
            'performance' => $ticketService->performanceByTier(),
            'recentTickets' => $ticketService->recentTickets(12),
            'legCalibration' => $ticketService->legCalibration(),
        ]);
    }

    public function regenerate(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'ticket_signature' => ['required', 'string', 'size:64'],
        ]);
        $today = Carbon::now(self::TIMEZONE)->startOfDay();
        $date = Carbon::parse($data['date'], self::TIMEZONE)->startOfDay();
        abort_unless($date->isSameDay($today) || $date->isSameDay($today->copy()->addDay()), 404);

        $sessionKey = 'montante.excluded.'.$date->toDateString();
        $excluded = $request->session()->get($sessionKey, []);
        $excluded[] = $data['ticket_signature'];
        $request->session()->put($sessionKey, array_values(array_unique(array_slice($excluded, -100))));

        return redirect()->route('montante.index', ['date' => $date->toDateString()]);
    }
}
