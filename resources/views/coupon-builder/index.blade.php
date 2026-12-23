<x-app-layout>
    <div class="cb-page">
        <header class="cb-masthead">
            <div class="cb-masthead-copy">
                <p class="hm-kicker">Coupon personnalisé · Africa/Douala</p>
                <h1>Créer un coupon <span class="cb-serif">une cible, des cotes réelles.</span></h1>
                <p class="cb-deck">
                    Choisissez une cote cible et un nombre exact de matchs. Le modèle recherche les sélections parmi
                    les rencontres du jour choisi, avec des cotes bookmaker réelles et récentes.
                </p>
                <x-no-odds-note scope="coupon-builder" class="cb-no-odds" />
            </div>
            <aside class="cb-masthead-meta" aria-label="Paramètres actuels">
                <dl class="cb-meta-list">
                    <div>
                        <dt>Journée</dt>
                        <dd class="cb-meta-date">{{ $date->locale('fr')->translatedFormat('l d F Y') }}</dd>
                    </div>
                    <div>
                        <dt>Cible</dt>
                        <dd class="cb-meta-strong">{{ number_format((float) $targetOdds, 2, ',', ' ') }}</dd>
                    </div>
                    <div>
                        <dt>Matchs</dt>
                        <dd class="cb-meta-strong">{{ (int) $maxMatches }}</dd>
                    </div>
                    <div>
                        <dt>Plafond</dt>
                        <dd class="cb-meta-small">{{ number_format((float) $maximumOdds, 2, ',', ' ') }}</dd>
                    </div>
                </dl>
            </aside>
        </header>

        <section class="cb-form-section" aria-labelledby="coupon-form-title">
            <p class="hm-kicker">Paramètres</p>
            <h2 id="coupon-form-title">Construire la recherche</h2>

            <form method="POST" action="{{ route('coupon-builder.generate') }}" class="cb-form">
                @csrf
                <div class="cb-field">
                    <label for="target_odds">Cote cumulée souhaitée</label>
                    <input id="target_odds" name="target_odds" type="number" inputmode="decimal" min="1.30" max="1000" step="0.01" required
                        value="{{ old('target_odds', $targetOdds) }}"
                        aria-describedby="target-odds-help">
                    <p id="target-odds-help" class="cb-help">Le coupon vise cette cote, sans dépasser 5 % au-dessus. Maximum autorisé : {{ number_format((float) $maximumOdds, 2, ',', ' ') }}.</p>
                </div>

                <div class="cb-field">
                    <label for="max_matches">Nombre exact de matchs</label>
                    <input id="max_matches" name="max_matches" type="number" inputmode="numeric" min="2" max="20" step="1" required
                        value="{{ old('max_matches', $maxMatches) }}"
                        aria-describedby="matches-help">
                    <p id="matches-help" class="cb-help">Entre 2 et 20. Le coupon contiendra exactement ce nombre de matchs distincts.</p>
                </div>

                <div class="cb-field">
                    <label for="date">Journée</label>
                    <select id="date" name="date" required>
                        <option value="{{ $today->toDateString() }}" @selected(old('date', $date->toDateString()) === $today->toDateString())>Aujourd’hui · {{ $today->format('d/m/Y') }}</option>
                        <option value="{{ $tomorrow->toDateString() }}" @selected(old('date', $date->toDateString()) === $tomorrow->toDateString())>Demain · {{ $tomorrow->format('d/m/Y') }}</option>
                    </select>
                    <p class="cb-help">Les cotes relevées doivent dater de moins de 24 heures.</p>
                </div>

                <button type="submit" class="cb-submit">
                    Générer le coupon <span aria-hidden="true">→</span>
                </button>
            </form>

            @if($errors->any())
                <div class="cb-errors" role="alert" aria-live="assertive">
                    <p>Vérifiez les paramètres du coupon :</p>
                    <ul>
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>

        @if($ticket)
            <section class="cb-ticket" aria-labelledby="coupon-result-title">
                <div class="cb-section-head">
                    <div class="cb-section-heading">
                        <p class="hm-kicker">Proposition pour le {{ $date->locale('fr')->translatedFormat('l d F Y') }}</p>
                        <h2 id="coupon-result-title">{{ count($ticket['selections']) }} matchs · cote obtenue {{ number_format((float) $ticket['combined_odds'], 2, ',', ' ') }}</h2>
                        <p class="cb-section-deck">Cible {{ number_format((float) $targetOdds, 2, ',', ' ') }} · maximum autorisé {{ number_format((float) $maximumOdds, 2, ',', ' ') }}</p>
                    </div>
                    <div class="cb-ticket-prob">
                        <span>Probabilité conjointe estimée</span>
                        <strong>{{ number_format((float) $ticket['combined_probability'] * 100, 2, ',', ' ') }} %</strong>
                    </div>
                </div>

                <ol class="cb-selections" aria-label="Sélections du coupon">
                    @foreach($ticket['selections'] as $index => $selection)
                        <li class="cb-selection">
                            <span class="cb-selection-rank">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                            <div class="cb-selection-main">
                                <strong class="cb-selection-match">{{ $selection['match_label'] }}</strong>
                                <span class="cb-selection-pick">{{ $selection['market_group'] }} · {{ $selection['selection_label'] }}</span>
                                <span class="cb-selection-meta">
                                    {{ $selection['league'] ?? 'Compétition' }}
                                    · {{ \Carbon\Carbon::parse($selection['match_date_utc'])->timezone('Africa/Douala')->format('d/m H:i') }} WAT
                                </span>
                            </div>
                            <div class="cb-selection-figures">
                                <div>
                                    <span>Probabilité modèle</span>
                                    <strong>{{ number_format((float) $selection['model_prob'] * 100, 1, ',', ' ') }} %</strong>
                                </div>
                                <div>
                                    <span>Cote bookmaker</span>
                                    <strong class="cb-odds">{{ number_format((float) $selection['odds'], 2, ',', ' ') }} · {{ $selection['odds_source'] }}</strong>
                                    <small>Relevée le {{ \Carbon\Carbon::parse($selection['odds_updated_at'])->timezone('Africa/Douala')->format('d/m à H:i') }}</small>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>

                <div class="cb-ticket-foot">
                    <p>La probabilité combinée multiplie les probabilités individuelles et suppose que les matchs sont indépendants. Les cotes peuvent changer chez le bookmaker ; vérifiez-les avant toute décision.</p>
                    <form method="POST" action="{{ route('coupon-builder.regenerate') }}">
                        @csrf
                        <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                        <input type="hidden" name="target_odds" value="{{ $targetOdds }}">
                        <input type="hidden" name="max_matches" value="{{ $maxMatches }}">
                        <input type="hidden" name="ticket_signature" value="{{ $ticketSignature }}">
                        <button type="submit" class="cb-regen-btn">Régénérer le coupon <span aria-hidden="true">↻</span></button>
                    </form>
                </div>
            </section>
        @elseif($generated)
            <section class="cb-empty-result" role="status" aria-live="polite">
                @if($alternativesExhausted)
                    <p class="hm-kicker">Variantes épuisées</p>
                    <h2>Toutes les variantes ont été proposées</h2>
                    <p>Aucun nouveau coupon distinct ne respecte ces paramètres et les cotes disponibles. Vous pouvez modifier la cible, le nombre de matchs ou la journée, ou relancer la recherche pour réinitialiser les variantes.</p>
                @else
                    <p class="hm-kicker">Aucun résultat</p>
                    <h2>Aucun coupon conforme trouvé</h2>
                    <p>
                        {{ $candidateCount }} sélection(s) éligible(s) couvrent {{ $candidateMatchCount }} match(s) distinct(s). Il faut exactement {{ $maxMatches }} matchs distincts et une cote cumulée comprise entre {{ number_format((float) $targetOdds, 2, ',', ' ') }} et {{ number_format((float) $maximumOdds, 2, ',', ' ') }}.
                    </p>
                    @if($candidateMatchCount < 2)
                        <p>Il manque des matchs avec pronostic officiel et cote bookmaker récente pour construire un coupon vérifiable.</p>
                    @elseif($candidateMatchCount < (int) $maxMatches)
                        <p>Le nombre de matchs distincts disponibles est inférieur au nombre demandé.</p>
                    @elseif($minimumCombinedOdds !== null && $minimumCombinedOdds > (float) $maximumOdds)
                        <p>Avec exactement {{ $maxMatches }} matchs, la cote cumulée minimale disponible est {{ number_format((float) $minimumCombinedOdds, 2, ',', ' ') }}. Elle dépasse le plafond de {{ number_format((float) $maximumOdds, 2, ',', ' ') }}.</p>
                    @else
                        <p>Les cotes admissibles ne permettent pas d’atteindre la cible dans la marge autorisée avec ce nombre exact de matchs.</p>
                    @endif
                    @if($candidateMatchCount >= 2 && $candidateMatchCount < (int) $maxMatches)
                        <form method="POST" action="{{ route('coupon-builder.generate') }}" class="cb-retry">
                            @csrf
                            <input type="hidden" name="target_odds" value="{{ $targetOdds }}">
                            <input type="hidden" name="max_matches" value="{{ $candidateMatchCount }}">
                            <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                            <p>Vous pouvez conserver la cote cible et essayer avec tous les matchs distincts actuellement disponibles.</p>
                            <button type="submit" class="cb-regen-btn">Essayer avec {{ $candidateMatchCount }} matchs disponibles</button>
                        </form>
                    @elseif($minimumCombinedOdds !== null && $minimumCombinedOdds > (float) $maximumOdds)
                        <form method="POST" action="{{ route('coupon-builder.generate') }}" class="cb-retry">
                            @csrf
                            <input type="hidden" name="target_odds" value="{{ number_format((float) $minimumCombinedOdds, 2, '.', '') }}">
                            <input type="hidden" name="max_matches" value="{{ $maxMatches }}">
                            <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                            <p>Vous pouvez conserver le nombre de matchs et relancer à partir de la cote minimale calculée sur les prix disponibles.</p>
                            <button type="submit" class="cb-regen-btn">Réessayer avec une cible de {{ number_format((float) $minimumCombinedOdds, 2, ',', ' ') }}</button>
                        </form>
                    @endif
                @endif
                <p class="cb-empty-note">Seules les cotes bookmaker réelles, identifiées et relevées depuis moins de 24 heures sont utilisées. Aucune cote estimée par le modèle n’est ajoutée.</p>
                <x-no-odds-note scope="coupon-builder" class="cb-no-odds" />
            </section>
        @endif

        <p class="cb-responsible">
            <strong>À retenir</strong>
            <span>Estimation expérimentale, sans garantie de résultat. Vérifiez les cotes auprès du bookmaker avant toute décision.</span>
        </p>
    </div>
</x-app-layout>
