<x-app-layout>
<div class="max-w-6xl mx-auto space-y-6">
    <section class="rounded-2xl border border-line bg-gradient-to-br from-bronze/10 via-card to-panel p-6 sm:p-9">
        <p class="mono text-xs uppercase tracking-[0.2em] text-bronze">Sélection quotidienne · Africa/Douala</p>
        <div class="mt-3 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight">Montante</h1>
                <p class="mt-2 max-w-2xl text-ink-muted">Le modèle recherche 2 à 4 sélections fortes, avec des cotes bookmaker récentes et une cote totale comprise entre 2,02 et 2,80.</p>
            </div>
        </div>
    </section>

    <nav class="flex gap-2" aria-label="Journée de la proposition">
        <a href="{{ route('montante.index', ['date' => $today->toDateString()]) }}" class="rounded-lg border px-4 py-2 text-sm font-semibold transition-colors {{ $date->isSameDay($today) ? 'border-bronze bg-bronze/15 text-bronze' : 'border-line bg-card text-ink-muted hover:text-ink' }}">Aujourd’hui</a>
        <a href="{{ route('montante.index', ['date' => $tomorrow->toDateString()]) }}" class="rounded-lg border px-4 py-2 text-sm font-semibold transition-colors {{ $date->isSameDay($tomorrow) ? 'border-bronze bg-bronze/15 text-bronze' : 'border-line bg-card text-ink-muted hover:text-ink' }}">Demain</a>
    </nav>

    @if($ticket)
        <section class="rounded-xl border border-line bg-card p-5 sm:p-7">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-4">
                <div>
                    <p class="mono text-xs uppercase tracking-widest text-ink-muted">Proposition du {{ $date->locale('fr')->translatedFormat('d F Y') }}</p>
                    <h2 class="mt-1 text-xl font-bold">{{ count($ticket['selections']) }} matchs · cote totale {{ number_format($ticket['combined_odds'], 2, ',', ' ') }}</h2>
                </div>
                <div class="rounded-lg bg-success/10 px-4 py-2 text-right">
                    <div class="mono text-xs text-ink-muted">Probabilité conjointe estimée</div>
                    <div class="text-xl font-bold text-success">{{ number_format($ticket['combined_probability'] * 100, 1, ',', ' ') }} %</div>
                </div>
            </div>

            <form method="POST" action="{{ route('montante.regenerate') }}" class="mt-4">
                @csrf
                <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                <input type="hidden" name="ticket_signature" value="{{ $ticketSignature }}">
                <button type="submit" class="rounded-md border border-bronze/50 px-4 py-2 text-sm font-semibold text-bronze hover:bg-bronze/10">Régénérer le coupon</button>
            </form>

            <ol class="mt-4 divide-y divide-line">
                @foreach($ticket['selections'] as $selection)
                    <li class="grid gap-2 py-4 sm:grid-cols-[1fr_auto] sm:items-center">
                        <div>
                            <div class="font-semibold">{{ $selection['match_label'] ?? 'Match' }}</div>
                            <div class="mt-1 text-sm text-ink-muted">{{ $selection['league'] ?? 'Compétition' }} · {{ $selection['selection_label'] ?? 'Sélection' }}</div>
                            <div class="mt-1 mono text-xs text-ink-muted">
                                {{ \Carbon\Carbon::parse($selection['match_date_utc'])->timezone('Africa/Douala')->format('H:i') }} WAT
                                · {{ $selection['odds_source'] }} · cote {{ number_format((float) $selection['odds'], 2, ',', ' ') }}
                            </div>
                        </div>
                        <div class="sm:text-right">
                            <span class="font-bold text-success">{{ number_format((float) $selection['model_prob'] * 100, 1, ',', ' ') }} %</span>
                            <div class="text-xs text-ink-muted">probabilité modèle</div>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @else
        <section class="rounded-xl border border-line bg-card p-6 sm:p-8">
            <h2 class="text-lg font-bold">Pas de combinaison suffisamment fiable pour cette journée</h2>
            <p class="mt-2 text-ink-muted">{{ $eligibleLegs }} sélection(s) vérifient les critères de qualité. Il faut au moins deux matchs distincts dont les cotes bookmaker sont récentes et dont la combinaison atteint au minimum 2,02, sans dépasser 2,80.</p>
            @if($alternativesExhausted)
                <p class="mt-3 text-sm text-bronze">Toutes les variantes disponibles ont été proposées; la première proposition est de nouveau affichée.</p>
            @endif
            <p class="mt-3 text-sm text-ink-muted">Aucune cote indicative calculée par le modèle n’est utilisée pour compléter artificiellement le ticket.</p>
        </section>
    @endif

    <p class="text-xs leading-relaxed text-ink-muted">Estimation expérimentale, sans garantie de résultat. La probabilité combinée multiplie les probabilités du modèle et suppose les matchs indépendants. Vérifie les cotes auprès du bookmaker avant toute décision.</p>
</div>
</x-app-layout>
