<x-app-layout>
<div class="max-w-6xl mx-auto space-y-6">
    <section class="rounded-2xl border border-line bg-gradient-to-br from-bronze/10 via-card to-panel p-6 sm:p-9">
        <p class="mono text-xs uppercase tracking-[0.2em] text-bronze">Sélection quotidienne · Africa/Douala</p>
        <div class="mt-3 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight">Montante</h1>
                <p class="mt-2 max-w-2xl text-ink-muted">Le modèle recherche 2 à 4 sélections fortes parmi les pronostics publiés sur la page principale, avec des cotes bookmaker récentes et une cote totale comprise entre 2,02 et 2,80. Un coupon est proposé chaque matin et enregistré pour la journée. Si aucune combinaison publiée n'est possible, le bassin des marchés cotés est utilisé et la page le signale.</p>
            </div>
        </div>
    </section>

    <nav class="flex gap-2" aria-label="Journée de la proposition">
        <a href="{{ route('montante.index', ['date' => $today->toDateString()]) }}" class="rounded-lg border px-4 py-2 text-sm font-semibold transition-colors {{ $date->isSameDay($today) ? 'border-bronze bg-bronze/15 text-bronze' : 'border-line bg-card text-ink-muted hover:text-ink' }}">Aujourd’hui</a>
        <a href="{{ route('montante.index', ['date' => $tomorrow->toDateString()]) }}" class="rounded-lg border px-4 py-2 text-sm font-semibold transition-colors {{ $date->isSameDay($tomorrow) ? 'border-bronze bg-bronze/15 text-bronze' : 'border-line bg-card text-ink-muted hover:text-ink' }}">Demain</a>
    </nav>

    @if($ticket)
        @if($offPublished)
            <section class="rounded-xl border border-bronze/50 bg-bronze/10 p-4 sm:p-5">
                <p class="font-semibold text-bronze">Sélections hors pronostic publié</p>
                <p class="mt-1 text-sm text-ink-muted">Aucune combinaison n'était possible avec les seuls pronostics publiés de la page principale. Ce coupon utilise d'autres marchés cotés par le bookmaker pour la même journée.</p>
            </section>
        @endif
        @unless($tierIsStrict)
            <section class="rounded-xl border border-bronze/50 bg-bronze/10 p-4 sm:p-5">
                <p class="font-semibold text-bronze">Proposition avec {{ $tier['name'] }}</p>
                <p class="mt-1 text-sm text-ink-muted">Aucune combinaison ne respectait les critères stricts. Ce coupon utilise : probabilité minimale {{ number_format($tier['min_prob'] * 100, 0, ',', ' ') }} %, cote totale {{ number_format($tier['min_odds'], 2, ',', ' ') }} à {{ number_format($tier['max_odds'], 2, ',', ' ') }}, cotes de moins de {{ $tier['max_age_hours'] }} heures. Le risque est plus élevé que pour un coupon strict.</p>
            </section>
        @endunless
        <section class="rounded-xl border border-line bg-card p-5 sm:p-7">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-4">
                <div>
                    <p class="mono text-xs uppercase tracking-widest text-ink-muted">Proposition du {{ $date->locale('fr')->translatedFormat('d F Y') }}{{ $isDaily ? ' · coupon du jour enregistré' : ' · variante' }}</p>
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
            <h2 class="text-lg font-bold">Pas de combinaison possible pour cette journée</h2>
            <p class="mt-2 text-ink-muted">{{ $eligibleLegs }} sélection(s) vérifient les critères de qualité. Il faut au moins deux matchs distincts dont les cotes bookmaker sont récentes et dont la combinaison atteint une cote totale suffisante, y compris avec les critères élargis.</p>
            <p class="mt-2 text-ink-muted">Sans cote bookmaker récente pour au moins deux matchs, aucun coupon vérifiable ne peut être proposé : le modèle refuse d'inventer un prix.</p>
            @if($alternativesExhausted)
                <p class="mt-3 text-sm text-bronze">Toutes les variantes disponibles ont été proposées; la première proposition est de nouveau affichée.</p>
            @endif
            <p class="mt-3 text-sm text-ink-muted">Aucune cote indicative calculée par le modèle n’est utilisée pour compléter artificiellement le ticket.</p>
        </section>
    @endif

    <section class="rounded-xl border border-line bg-card p-5 sm:p-7">
        <h2 class="text-lg font-bold">Résultats des coupons</h2>
        <p class="mt-1 text-sm text-ink-muted">Chaque coupon enregistré est réglé sur les scores réels : la page dit s'il a gagné ou perdu, et le verdict de chaque sélection.</p>

        @if($recentTickets->isEmpty())
            <p class="mt-3 text-sm text-ink-muted">Aucun coupon enregistré pour le moment.</p>
        @else
            <div class="mt-4 space-y-4">
                @foreach($recentTickets as $item)
                    <article class="rounded-lg border border-line p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <span class="font-semibold">{{ $item['date'] }}</span>
                                <span class="ml-2 text-xs text-ink-muted">{{ $item['tier_label'] }}{{ $item['is_daily'] ? ' · coupon du jour' : ' · variante' }}</span>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="mono text-sm text-ink-muted">cote {{ number_format($item['odds'], 2, ',', ' ') }}</span>
                                <span class="rounded-md px-2 py-0.5 text-sm font-semibold {{ $item['status'] === 'WON' ? 'bg-success/15 text-success' : ($item['status'] === 'LOST' ? 'bg-bronze/15 text-bronze' : 'bg-element text-ink-muted') }}">{{ $item['status_label'] }}</span>
                                @if($item['profit_units'] !== null && in_array($item['status'], ['WON', 'LOST'], true))
                                    <span class="mono text-sm {{ $item['profit_units'] > 0 ? 'text-success' : 'text-bronze' }}">{{ ($item['profit_units'] > 0 ? '+' : '').number_format($item['profit_units'], 2, ',', ' ') }} u</span>
                                @endif
                            </div>
                        </div>
                        <ul class="mt-3 space-y-1 text-sm">
                            @foreach($item['legs'] as $leg)
                                <li class="flex flex-wrap items-center justify-between gap-2">
                                    <span>{{ $leg['match_label'] }} · {{ $leg['selection_label'] }}@if($leg['score']) <span class="mono text-ink-muted">({{ $leg['score'] }})</span>@endif</span>
                                    <span class="{{ $leg['outcome'] === 'WON' ? 'text-success' : ($leg['outcome'] === 'LOST' ? 'text-bronze' : 'text-ink-muted') }}">{{ $leg['outcome_label'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    @if(!empty($legCalibration))
        <section class="rounded-xl border border-line bg-card p-5 sm:p-7">
            <h2 class="text-lg font-bold">Apprentissage par famille de marché</h2>
            <p class="mt-1 text-sm text-ink-muted">Les jambes des coupons terminés corrigent les probabilités des propositions suivantes (facteur borné 0,80–1,25, échantillon minimal 15 jambes réglées).</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-sm" style="border-collapse: collapse;">
                    <thead>
                        <tr class="text-ink-muted" style="text-align: left;">
                            <th class="py-2 pr-3">Famille</th>
                            <th class="py-2 pr-3">Jambes réglées</th>
                            <th class="py-2 pr-3">Taux réel</th>
                            <th class="py-2 pr-3">Prob. annoncée</th>
                            <th class="py-2">Facteur</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($legCalibration as $family => $row)
                            <tr class="border-t border-line">
                                <td class="py-2 pr-3 font-semibold">{{ $family }}</td>
                                <td class="mono py-2 pr-3">{{ $row['n'] }}</td>
                                <td class="mono py-2 pr-3">{{ $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                                <td class="mono py-2 pr-3">{{ $row['mean_probability'] !== null ? number_format($row['mean_probability'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                                <td class="mono py-2">{{ number_format($row['factor'], 2, ',', ' ') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @php
        $tierNames = ['strict' => 'Strict', 'elargi' => 'Élargi', 'repli' => 'Repli'];
        $hasMeasurement = $performance->contains(fn ($row) => $row['settled'] > 0);
    @endphp
    <section class="rounded-xl border border-line bg-card p-5 sm:p-7">
        <h2 class="text-lg font-bold">Performance réelle par palier</h2>
        <p class="mt-1 text-sm text-ink-muted">Coupons Montante proposés puis réglés sur les scores réels. Le profit vaut pour une unité misée. Les coupons remboursés ne comptent pas dans le taux.</p>

        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-sm" style="border-collapse: collapse;">
                <thead>
                    <tr class="text-ink-muted" style="text-align: left;">
                        <th class="py-2 pr-3">Palier</th>
                        <th class="py-2 pr-3">Réglés</th>
                        <th class="py-2 pr-3">Gagnés</th>
                        <th class="py-2 pr-3">Taux de réussite</th>
                        <th class="py-2 pr-3">Cote moyenne</th>
                        <th class="py-2">Profit par unité</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(['strict', 'elargi', 'repli'] as $tierKey)
                        @php $row = $performance->get($tierKey); @endphp
                        <tr class="border-t border-line">
                            <td class="py-2 pr-3 font-semibold">{{ $tierNames[$tierKey] }}</td>
                            <td class="mono py-2 pr-3">{{ $row['settled'] ?? 0 }}</td>
                            <td class="mono py-2 pr-3">{{ $row['won'] ?? 0 }}</td>
                            <td class="mono py-2 pr-3">{{ $row && $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                            <td class="mono py-2 pr-3">{{ $row && $row['average_odds'] !== null ? number_format((float) $row['average_odds'], 2, ',', ' ') : '—' }}</td>
                            <td class="mono py-2 {{ ($row['profit_per_unit'] ?? 0) > 0 ? 'text-success' : (($row['profit_per_unit'] ?? 0) < 0 ? 'text-bronze' : '') }}">
                                {{ $row && $row['profit_per_unit'] !== null ? (($row['profit_per_unit'] > 0 ? '+' : '').number_format($row['profit_per_unit'], 3, ',', ' ')) : '—' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @unless($hasMeasurement)
            <p class="mt-3 text-sm text-ink-muted">Aucun coupon Montante n'est encore réglé. La mesure apparaîtra ici après le règlement des matchs.</p>
        @endunless
    </section>

    <p class="text-xs leading-relaxed text-ink-muted">Estimation expérimentale, sans garantie de résultat. La probabilité combinée multiplie les probabilités du modèle et suppose les matchs indépendants. Vérifie les cotes auprès du bookmaker avant toute décision.</p>
</div>
</x-app-layout>
