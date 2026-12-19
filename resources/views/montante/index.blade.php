<x-app-layout>
    <div class="mt-page">
        <header class="mt-masthead">
            <div class="mt-masthead-copy">
                <p class="hm-kicker">Sélection quotidienne · Africa/Douala</p>
                <h1>Montante <span class="mt-serif">un coupon bâti, pas deviné.</span></h1>
                <p class="mt-deck">
                    Le modèle recherche 2 à 4 sélections fortes parmi les pronostics publiés sur la page principale,
                    avec des cotes bookmaker récentes et une cote totale comprise entre 2,02 et 2,80. Un coupon est proposé
                    chaque matin et enregistré pour la journée. Si aucune combinaison publiée n’est possible, le bassin
                    des marchés cotés est utilisé et la page le signale.
                </p>
                <x-no-odds-note scope="montante" class="mt-no-odds" />
            </div>
            <aside class="mt-masthead-meta" aria-label="Journée affichée">
                <dl class="mt-meta-list">
                    <div>
                        <dt>Journée</dt>
                        <dd class="mt-meta-date">{{ $date->locale('fr')->translatedFormat('l d F Y') }}</dd>
                    </div>
                    <div>
                        <dt>Type</dt>
                        <dd class="mt-meta-small">{{ $ticket ? ($isDaily ? 'Coupon du jour' : 'Variante') : 'Aucun coupon' }}</dd>
                    </div>
                    @if($ticket)
                        <div>
                            <dt>Palier</dt>
                            <dd class="mt-meta-small">{{ $tier['name'] }}</dd>
                        </div>
                    @endif
                </dl>
            </aside>
        </header>

        <nav class="mt-days" aria-label="Journée de la proposition">
            <a href="{{ route('montante.index', ['date' => $today->toDateString()]) }}" class="mt-day {{ $date->isSameDay($today) ? 'is-active' : '' }}">Aujourd’hui</a>
            <a href="{{ route('montante.index', ['date' => $tomorrow->toDateString()]) }}" class="mt-day {{ $date->isSameDay($tomorrow) ? 'is-active' : '' }}">Demain</a>
        </nav>

        @if($offPublished)
            <section class="mt-callout">
                <strong>Sélections hors pronostic publié</strong>
                <p>Aucune combinaison n’était possible avec les seuls pronostics publiés de la page principale. Ce coupon utilise d’autres marchés cotés par le bookmaker pour la même journée.</p>
            </section>
        @endif
        @unless($tierIsStrict)
            @if($ticket && $tier)
                <section class="mt-callout">
                    <strong>Proposition avec {{ $tier['name'] }}</strong>
                    <p>Aucune combinaison ne respectait les critères stricts. Ce coupon utilise : probabilité minimale {{ number_format($tier['min_prob'] * 100, 0, ',', ' ') }} %, cote totale {{ number_format($tier['min_odds'], 2, ',', ' ') }} à {{ number_format($tier['max_odds'], 2, ',', ' ') }}, cotes de moins de {{ $tier['max_age_hours'] }} heures. Le risque est plus élevé que pour un coupon strict.</p>
                </section>
            @endif
        @endunless

        @if($ticket)
            <section class="mt-ticket" aria-label="Proposition Montante">
                <div class="mt-section-head">
                    <div class="mt-section-heading">
                        <p class="hm-kicker">Proposition du {{ $date->locale('fr')->translatedFormat('d F Y') }}{{ $isDaily ? ' · coupon du jour enregistré' : ' · variante' }}</p>
                        <h2>{{ count($ticket['selections']) }} matchs · cote totale {{ number_format($ticket['combined_odds'], 2, ',', ' ') }}</h2>
                    </div>
                    <div class="mt-ticket-prob">
                        <span>Probabilité conjointe estimée</span>
                        <strong>{{ number_format($ticket['combined_probability'] * 100, 1, ',', ' ') }} %</strong>
                    </div>
                </div>

                <form method="POST" action="{{ route('montante.regenerate') }}" class="mt-regenerate">
                    @csrf
                    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                    <input type="hidden" name="ticket_signature" value="{{ $ticketSignature }}">
                    <button type="submit" class="mt-regen-btn">Régénérer le coupon <span aria-hidden="true">↻</span></button>
                </form>

                <ol class="mt-selections">
                    @foreach($ticket['selections'] as $index => $selection)
                        <li class="mt-selection">
                            <span class="mt-selection-rank">{{ str_pad($index + 1, 2, '0', STR_PAD_LEFT) }}</span>
                            <div class="mt-selection-main">
                                <strong class="mt-selection-match">{{ $selection['match_label'] ?? 'Match' }}</strong>
                                <span class="mt-selection-pick">{{ $selection['league'] ?? 'Compétition' }} · {{ $selection['selection_label'] ?? 'Sélection' }}</span>
                                <span class="mt-selection-meta">
                                    {{ \Carbon\Carbon::parse($selection['match_date_utc'])->timezone('Africa/Douala')->format('H:i') }} WAT
                                    · {{ $selection['odds_source'] }} · cote {{ number_format((float) $selection['odds'], 2, ',', ' ') }}
                                </span>
                            </div>
                            <div class="mt-selection-prob">
                                <strong>{{ number_format((float) $selection['model_prob'] * 100, 1, ',', ' ') }} %</strong>
                                <span>probabilité modèle</span>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        @else
            <section class="mt-empty">
                <p class="hm-kicker">Journée sans coupon</p>
                <h2>Pas de combinaison possible pour cette journée</h2>
                <p>{{ $eligibleLegs }} sélection(s) vérifient les critères de qualité. Il faut au moins deux matchs distincts dont les cotes bookmaker sont récentes et dont la combinaison atteint une cote totale suffisante, y compris avec les critères élargis.</p>
                <p>Sans cote bookmaker récente pour au moins deux matchs, aucun coupon vérifiable ne peut être proposé : le modèle refuse d’inventer un prix.</p>
                @if($alternativesExhausted)
                    <p class="mt-empty-note">Toutes les variantes disponibles ont été proposées ; la première proposition est de nouveau affichée.</p>
                @endif
                <p>Aucune cote indicative calculée par le modèle n’est utilisée pour compléter artificiellement le ticket.</p>
                <x-no-odds-note scope="montante" class="mt-no-odds" />
            </section>
        @endif

        <section class="mt-history" aria-label="Résultats des coupons">
            <div class="mt-section-head">
                <div class="mt-section-heading">
                    <p class="hm-kicker">Historique</p>
                    <h2>Résultats des coupons</h2>
                    <p class="mt-section-deck">Chaque coupon enregistré est réglé sur les scores réels : la page dit s’il a gagné ou perdu, et le verdict de chaque sélection.</p>
                </div>
            </div>

            @if($recentTickets->isEmpty())
                <div class="mt-empty-line">Aucun coupon enregistré pour le moment.</div>
            @else
                <div class="mt-tickets">
                    @foreach($recentTickets as $item)
                        <article class="mt-ticket-row">
                            <div class="mt-ticket-top">
                                <div class="mt-ticket-id">
                                    <strong>{{ $item['date'] }}</strong>
                                    <span>{{ $item['tier_label'] }}{{ $item['is_daily'] ? ' · coupon du jour' : ' · variante' }}</span>
                                </div>
                                <div class="mt-ticket-figures">
                                    <span class="mt-ticket-odds">cote {{ number_format($item['odds'], 2, ',', ' ') }}</span>
                                    <span class="mt-badge {{ $item['status'] === 'WON' ? 'is-win' : ($item['status'] === 'LOST' ? 'is-loss' : '') }}">{{ $item['status_label'] }}</span>
                                    @if($item['profit_units'] !== null && in_array($item['status'], ['WON', 'LOST'], true))
                                        <span class="mt-profit {{ $item['profit_units'] > 0 ? 'is-positive' : 'is-negative' }}">{{ ($item['profit_units'] > 0 ? '+' : '').number_format($item['profit_units'], 2, ',', ' ') }} u</span>
                                    @endif
                                </div>
                            </div>
                            <ul class="mt-legs">
                                @foreach($item['legs'] as $leg)
                                    <li>
                                        <span class="mt-leg-label">
                                            {{ $leg['match_label'] }} · {{ $leg['selection_label'] }}@if($leg['score']) <small>({{ $leg['score'] }})</small>@endif
                                        </span>
                                        <span class="mt-leg-outcome {{ $leg['outcome'] === 'WON' ? 'is-win' : ($leg['outcome'] === 'LOST' ? 'is-loss' : '') }}">{{ $leg['outcome_label'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        @php
            $tierNames = ['strict' => 'Strict', 'elargi' => 'Élargi', 'repli' => 'Repli'];
            $hasMeasurement = $performance->contains(fn ($row) => $row['settled'] > 0);
        @endphp

        <div class="mt-tables">
            @if(!empty($legCalibration))
                <section class="mt-table-block" aria-label="Apprentissage par famille de marché">
                    <p class="hm-kicker">Calibrage</p>
                    <h2>Apprentissage par famille de marché</h2>
                    <p class="mt-section-deck">Les jambes des coupons terminés corrigent les probabilités des propositions suivantes (facteur borné 0,80–1,25, échantillon minimal 15 jambes réglées).</p>
                    <div class="mt-table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Famille</th>
                                    <th>Jambes réglées</th>
                                    <th>Taux réel</th>
                                    <th>Prob. annoncée</th>
                                    <th>Facteur</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($legCalibration as $family => $row)
                                    <tr>
                                        <td class="mt-strong">{{ $family }}</td>
                                        <td class="mt-mono">{{ $row['n'] }}</td>
                                        <td class="mt-mono">{{ $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                                        <td class="mt-mono">{{ $row['mean_probability'] !== null ? number_format($row['mean_probability'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                                        <td class="mt-mono">{{ number_format($row['factor'], 2, ',', ' ') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            <section class="mt-table-block" aria-label="Performance réelle par palier">
                <p class="hm-kicker">Mesure</p>
                <h2>Performance réelle par palier</h2>
                <p class="mt-section-deck">Coupons Montante proposés puis réglés sur les scores réels. Le profit vaut pour une unité misée. Les coupons remboursés ne comptent pas dans le taux.</p>
                <div class="mt-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Palier</th>
                                <th>Réglés</th>
                                <th>Gagnés</th>
                                <th>Taux de réussite</th>
                                <th>Cote moyenne</th>
                                <th>Profit par unité</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach(['strict', 'elargi', 'repli'] as $tierKey)
                                @php $row = $performance->get($tierKey); @endphp
                                <tr>
                                    <td class="mt-strong">{{ $tierNames[$tierKey] }}</td>
                                    <td class="mt-mono">{{ $row['settled'] ?? 0 }}</td>
                                    <td class="mt-mono">{{ $row['won'] ?? 0 }}</td>
                                    <td class="mt-mono">{{ $row && $row['hit_rate'] !== null ? number_format($row['hit_rate'] * 100, 1, ',', ' ').' %' : '—' }}</td>
                                    <td class="mt-mono">{{ $row && $row['average_odds'] !== null ? number_format((float) $row['average_odds'], 2, ',', ' ') : '—' }}</td>
                                    <td class="mt-mono {{ ($row['profit_per_unit'] ?? 0) > 0 ? 'is-positive' : (($row['profit_per_unit'] ?? 0) < 0 ? 'is-negative' : '') }}">
                                        {{ $row && $row['profit_per_unit'] !== null ? (($row['profit_per_unit'] > 0 ? '+' : '').number_format($row['profit_per_unit'], 3, ',', ' ')) : '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @unless($hasMeasurement)
                    <p class="mt-table-note">Aucun coupon Montante n’est encore réglé. La mesure apparaîtra ici après le règlement des matchs.</p>
                @endunless
            </section>
        </div>

        <p class="mt-responsible">
            <strong>À retenir</strong>
            <span>Estimation expérimentale, sans garantie de résultat. La probabilité combinée multiplie les probabilités du modèle et suppose les matchs indépendants. Vérifie les cotes auprès du bookmaker avant toute décision.</span>
        </p>
    </div>
</x-app-layout>
