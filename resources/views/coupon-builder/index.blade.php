<x-app-layout>
    <div class="mx-auto max-w-5xl space-y-6">
        <section class="rounded-2xl border border-line bg-gradient-to-br from-bronze/10 via-card to-panel p-6 sm:p-8">
            <p class="mono text-xs uppercase tracking-[0.2em] text-bronze">Coupon personnalisé · Africa/Douala</p>
            <h1 class="mt-3 text-3xl font-semibold text-ink">Créer un coupon</h1>
            <p class="mt-2 max-w-3xl leading-relaxed text-ink-muted">
                Choisis une cote cible et un nombre exact de matchs. Le modèle recherche les sélections parmi les rencontres du jour choisi, avec des cotes bookmaker réelles et récentes.
            </p>
        </section>

        <section class="rounded-2xl border border-line bg-card p-5 sm:p-7" aria-labelledby="coupon-form-title">
            <h2 id="coupon-form-title" class="sr-only">Paramètres du coupon</h2>
            <form method="POST" action="{{ route('coupon-builder.generate') }}" class="grid gap-5 lg:grid-cols-[1fr_1fr_1fr_auto] lg:items-end">
                @csrf
                <div>
                    <label for="target_odds" class="mb-2 block text-sm font-semibold text-ink">Cote cumulée souhaitée</label>
                    <input id="target_odds" name="target_odds" type="number" inputmode="decimal" min="1.30" max="1000" step="0.01" required
                        value="{{ old('target_odds', $targetOdds) }}"
                        class="w-full rounded-lg border border-line bg-panel px-4 py-3 text-lg text-ink focus:border-bronze focus:outline-none focus:ring-2 focus:ring-bronze/20"
                        aria-describedby="target-odds-help">
                    <p id="target-odds-help" class="mt-2 text-xs leading-relaxed text-ink-muted">Le coupon vise cette cote, sans dépasser 5 % au-dessus. Maximum autorisé : {{ number_format((float) $targetOdds * 1.05, 2, ',', ' ') }}.</p>
                </div>

                <div>
                    <label for="max_matches" class="mb-2 block text-sm font-semibold text-ink">Nombre exact de matchs</label>
                    <input id="max_matches" name="max_matches" type="number" inputmode="numeric" min="2" max="20" step="1" required
                        value="{{ old('max_matches', $maxMatches) }}"
                        class="w-full rounded-lg border border-line bg-panel px-4 py-3 text-lg text-ink focus:border-bronze focus:outline-none focus:ring-2 focus:ring-bronze/20"
                        aria-describedby="matches-help">
                    <p id="matches-help" class="mt-2 text-xs leading-relaxed text-ink-muted">Entre 2 et 20. Le coupon contiendra exactement ce nombre de matchs distincts.</p>
                </div>

                <div>
                    <label for="date" class="mb-2 block text-sm font-semibold text-ink">Journée</label>
                    <select id="date" name="date" required class="w-full rounded-lg border border-line bg-panel px-4 py-3 text-lg text-ink focus:border-bronze focus:outline-none focus:ring-2 focus:ring-bronze/20">
                        <option value="{{ $today->toDateString() }}" @selected(old('date', $date->toDateString()) === $today->toDateString())>Aujourd’hui · {{ $today->format('d/m/Y') }}</option>
                        <option value="{{ $tomorrow->toDateString() }}" @selected(old('date', $date->toDateString()) === $tomorrow->toDateString())>Demain · {{ $tomorrow->format('d/m/Y') }}</option>
                    </select>
                </div>

                <button type="submit" class="min-h-12 rounded-lg bg-bronze px-6 py-3 font-bold text-canvas transition hover:bg-bronze-deep focus:outline-none focus:ring-2 focus:ring-bronze focus:ring-offset-2 focus:ring-offset-card">
                    Générer le coupon
                </button>
            </form>

            @if($errors->any())
                <div class="mt-5 rounded-lg border border-danger/40 bg-danger/10 p-4 text-sm text-danger" role="alert" aria-live="assertive">
                    <p class="font-semibold">Vérifie les paramètres du coupon :</p>
                    <ul class="mt-2 list-inside list-disc space-y-1">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>

        @if($ticket)
            <section class="overflow-hidden rounded-2xl border border-line bg-card" aria-labelledby="coupon-result-title">
                <div class="flex flex-col gap-4 border-b border-line p-5 sm:flex-row sm:items-center sm:justify-between sm:p-7">
                    <div>
                        <p class="mono text-xs uppercase tracking-widest text-bronze">Proposition pour le {{ $date->locale('fr')->translatedFormat('l d F Y') }}</p>
                        <h2 id="coupon-result-title" class="mt-2 text-xl font-bold text-ink">{{ count($ticket['selections']) }} matchs · cote obtenue {{ number_format((float) $ticket['combined_odds'], 2, ',', ' ') }}</h2>
                        <p class="mt-1 text-sm text-ink-muted">Cible {{ number_format((float) $targetOdds, 2, ',', ' ') }} · maximum autorisé {{ number_format((float) $maximumOdds, 2, ',', ' ') }}</p>
                    </div>
                    <div class="rounded-lg border border-success/30 bg-success/10 px-4 py-3 sm:text-right">
                        <div class="text-xs text-ink-muted">Probabilité conjointe estimée</div>
                        <div class="mono text-xl font-bold text-success">{{ number_format((float) $ticket['combined_probability'] * 100, 2, ',', ' ') }} %</div>
                    </div>
                </div>

                <ol class="divide-y divide-line px-5 sm:px-7" aria-label="Sélections du coupon">
                    @foreach($ticket['selections'] as $index => $selection)
                        <li class="grid gap-4 py-5 sm:grid-cols-[1fr_auto] sm:items-center">
                            <div class="min-w-0">
                                <div class="mono text-xs text-ink-muted">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }} · {{ $selection['league'] ?? 'Compétition' }} · {{ \Carbon\Carbon::parse($selection['match_date_utc'])->timezone('Africa/Douala')->format('d/m H:i') }} WAT</div>
                                <h3 class="mt-1 font-semibold text-ink">{{ $selection['match_label'] }}</h3>
                                <p class="mt-1 text-sm text-ink-muted">{{ $selection['market_group'] }} · {{ $selection['selection_label'] }}</p>
                            </div>
                            <div class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:text-right">
                                <div>
                                    <div class="text-xs text-ink-muted">Probabilité modèle</div>
                                    <div class="font-bold text-ink">{{ number_format((float) $selection['model_prob'] * 100, 1, ',', ' ') }} %</div>
                                </div>
                                <div>
                                    <div class="text-xs text-ink-muted">Cote bookmaker</div>
                                    <div class="font-bold text-bronze">{{ number_format((float) $selection['odds'], 2, ',', ' ') }} · {{ $selection['odds_source'] }}</div>
                                    <div class="text-[11px] text-ink-muted">Relevée le {{ \Carbon\Carbon::parse($selection['odds_updated_at'])->timezone('Africa/Douala')->format('d/m à H:i') }}</div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>

                <div class="flex flex-col gap-3 border-t border-line bg-panel/50 p-5 sm:flex-row sm:items-center sm:justify-between sm:px-7">
                    <p class="max-w-2xl text-xs leading-relaxed text-ink-muted">La probabilité combinée multiplie les probabilités individuelles et suppose que les matchs sont indépendants. Les cotes peuvent changer chez le bookmaker; vérifie-les avant toute décision.</p>
                    <form method="POST" action="{{ route('coupon-builder.regenerate') }}" class="shrink-0">
                        @csrf
                        <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                        <input type="hidden" name="target_odds" value="{{ $targetOdds }}">
                        <input type="hidden" name="max_matches" value="{{ $maxMatches }}">
                        <input type="hidden" name="ticket_signature" value="{{ $ticketSignature }}">
                        <button type="submit" class="w-full rounded-lg border border-bronze/50 px-5 py-3 text-sm font-semibold text-bronze transition hover:bg-bronze/10 focus:outline-none focus:ring-2 focus:ring-bronze sm:w-auto">Régénérer le coupon</button>
                    </form>
                </div>
            </section>
        @elseif($generated)
            <section class="rounded-2xl border border-line bg-card p-5 sm:p-7" role="status" aria-live="polite">
                @if($alternativesExhausted)
                    <h2 class="text-xl font-bold text-ink">Toutes les variantes ont été proposées</h2>
                    <p class="mt-2 text-ink-muted">Aucun nouveau coupon distinct ne respecte ces paramètres et les cotes disponibles. Tu peux modifier la cible, le nombre de matchs ou la journée, ou relancer la recherche pour réinitialiser les variantes.</p>
                @else
                    <h2 class="text-xl font-bold text-ink">Aucun coupon conforme trouvé</h2>
                    <p class="mt-2 text-ink-muted">
                        {{ $candidateCount }} sélection(s) éligible(s) couvrent {{ $candidateMatchCount }} match(s) distinct(s). Il faut exactement {{ $maxMatches }} matchs distincts et une cote cumulée comprise entre {{ number_format((float) $targetOdds, 2, ',', ' ') }} et {{ number_format((float) $maximumOdds, 2, ',', ' ') }}.
                    </p>
                    @if($candidateMatchCount < 2)
                        <p class="mt-3 text-sm text-ink-muted">Il manque des matchs avec pronostic officiel et cote bookmaker récente pour construire un coupon vérifiable.</p>
                    @elseif($candidateMatchCount < (int) $maxMatches)
                        <p class="mt-3 text-sm text-ink-muted">Le nombre de matchs distincts disponibles est inférieur au nombre demandé.</p>
                    @elseif($minimumCombinedOdds !== null && $minimumCombinedOdds > (float) $maximumOdds)
                        <p class="mt-3 text-sm text-ink-muted">Avec exactement {{ $maxMatches }} matchs, la cote cumulée minimale disponible est {{ number_format((float) $minimumCombinedOdds, 2, ',', ' ') }}. Elle dépasse le plafond de {{ number_format((float) $maximumOdds, 2, ',', ' ') }}.</p>
                    @else
                        <p class="mt-3 text-sm text-ink-muted">Les cotes admissibles ne permettent pas d’atteindre la cible dans la marge autorisée avec ce nombre exact de matchs.</p>
                    @endif
                    @if($candidateMatchCount >= 2 && $candidateMatchCount < (int) $maxMatches)
                        <form method="POST" action="{{ route('coupon-builder.generate') }}" class="mt-5 border-t border-line pt-4">
                            @csrf
                            <input type="hidden" name="target_odds" value="{{ $targetOdds }}">
                            <input type="hidden" name="max_matches" value="{{ $candidateMatchCount }}">
                            <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                            <p class="mb-3 text-sm text-ink-muted">Tu peux conserver la cote cible et essayer avec tous les matchs distincts actuellement disponibles.</p>
                            <button type="submit" class="rounded-lg border border-bronze/50 px-4 py-2.5 text-sm font-semibold text-bronze transition hover:bg-bronze/10 focus:outline-none focus:ring-2 focus:ring-bronze">
                                Essayer avec {{ $candidateMatchCount }} matchs disponibles
                            </button>
                        </form>
                    @elseif($minimumCombinedOdds !== null && $minimumCombinedOdds > (float) $maximumOdds)
                        <form method="POST" action="{{ route('coupon-builder.generate') }}" class="mt-5 border-t border-line pt-4">
                            @csrf
                            <input type="hidden" name="target_odds" value="{{ number_format((float) $minimumCombinedOdds, 2, '.', '') }}">
                            <input type="hidden" name="max_matches" value="{{ $maxMatches }}">
                            <input type="hidden" name="date" value="{{ $date->toDateString() }}">
                            <p class="mb-3 text-sm text-ink-muted">Tu peux conserver le nombre de matchs et relancer à partir de la cote minimale calculée sur les prix disponibles.</p>
                            <button type="submit" class="rounded-lg border border-bronze/50 px-4 py-2.5 text-sm font-semibold text-bronze transition hover:bg-bronze/10 focus:outline-none focus:ring-2 focus:ring-bronze">
                                Réessayer avec une cible de {{ number_format((float) $minimumCombinedOdds, 2, ',', ' ') }}
                            </button>
                        </form>
                    @endif
                @endif
                <p class="mt-3 text-xs text-ink-muted">Seules les cotes bookmaker réelles, identifiées et relevées depuis moins de 24 heures sont utilisées. Aucune cote estimée par le modèle n’est ajoutée.</p>
            </section>
        @endif
    </div>
</x-app-layout>
