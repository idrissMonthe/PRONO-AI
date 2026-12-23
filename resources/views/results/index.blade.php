<x-app-layout>
    <div class="rs-page">
        <header class="rs-masthead">
            <div class="rs-masthead-copy">
                <p class="hm-kicker">Historique · Africa/Douala</p>
                <h1>Résultats <span class="rs-serif">des pronostics</span></h1>
                <p class="rs-deck">Un suivi transparent des matchs analysés par PronoIA. Chaque verdict vient du règlement du marché réellement publié.</p>
            </div>
            <aside class="rs-masthead-meta" aria-label="État de l'historique">
                <dl class="rs-meta-list">
                    <div>
                        <dt>Rencontres affichées</dt>
                        <dd>{{ $results->total() }}</dd>
                    </div>
                    <div>
                        <dt>Page</dt>
                        <dd class="rs-meta-page">{{ $results->currentPage() }} / {{ max(1, $results->lastPage()) }}</dd>
                    </div>
                </dl>
            </aside>
        </header>

        <form method="GET" class="rs-filters">
            <div class="rs-field">
                <label for="rs-date">Date</label>
                <input id="rs-date" type="date" name="date" value="{{ request('date') }}">
            </div>
            <div class="rs-field">
                <label for="rs-league">Ligue</label>
                <input id="rs-league" type="text" name="league" value="{{ request('league') }}" placeholder="Ex. Premier League">
            </div>
            <div class="rs-filter-actions">
                <button class="hm-btn" type="submit">Filtrer</button>
                @if(request()->hasAny(['date', 'league']))
                    <a href="{{ route('results') }}" class="rs-reset">Réinitialiser</a>
                @endif
            </div>
        </form>

        @php
            $comboStats = $bigParlays['stats'];
        @endphp

        {{-- Historique des gros combinés : uniquement en tête de liste, pour ne pas
             le répéter à l'identique sur chaque page de résultats. --}}
        @if($results->onFirstPage() && $bigParlays['combos']->isNotEmpty())
            <section class="rs-parlays" aria-label="Historique des gros combinés">
                <div class="rs-section-head">
                    <div class="rs-section-heading">
                        <p class="hm-kicker">Gros combinés</p>
                        <h2>Ce que le modèle annonçait, et ce qui est arrivé</h2>
                        <p class="rs-section-deck">
                            Chaque gros combiné est rejoué sélection par sélection. Les marchés qu’un score final ne tranche pas
                            (mi-temps, corners, cartons, lignes asiatiques) restent « sans verdict » plutôt que d’être devinés.
                        </p>
                    </div>
                    <div class="rs-section-aside">
                        <span class="rs-count">{{ $comboStats['legs_won'] }} / {{ $comboStats['legs_settled'] }} sélections gagnantes</span>
                    </div>
                </div>

                @if($comboStats['legs_total'] > 0)
                    <dl class="rs-combo-stats">
                        <div>
                            <dt>Sélections réglées</dt>
                            <dd>{{ $comboStats['legs_settled'] }} / {{ $comboStats['legs_total'] }}</dd>
                        </div>
                        <div>
                            <dt>Gagnées</dt>
                            <dd>{{ $comboStats['legs_won'] }}</dd>
                        </div>
                        <div>
                            <dt>Perdues</dt>
                            <dd>{{ $comboStats['legs_lost'] }}</dd>
                        </div>
                        <div>
                            <dt>Taux de réussite</dt>
                            <dd>{{ $comboStats['hit_rate'] !== null ? number_format($comboStats['hit_rate'] * 100, 1).' %' : '—' }}</dd>
                        </div>
                        <div>
                            <dt>Combinés gagnés</dt>
                            <dd>{{ $comboStats['combos_won'] }} / {{ $comboStats['combos_total'] }}</dd>
                        </div>
                    </dl>
                @endif

                <div class="rs-combos">
                    @foreach($bigParlays['combos'] as $combo)
                        <details class="rs-combo">
                            <summary>
                                <span class="rs-combo-title">
                                    <strong>{{ $combo['date'] }} · {{ $combo['title'] }}</strong>
                                </span>
                                <span class="rs-combo-meta">
                                    <span>{{ $combo['legs_won'] }}/{{ $combo['legs_settled'] }} gagnées</span>
                                    @if($combo['odds'] !== null)<span>cote {{ number_format($combo['odds'], 2) }}</span>@endif
                                    @if($combo['probability'] !== null)<span>p. modèle {{ number_format($combo['probability'] * 100, 1) }} %</span>@endif
                                    <span class="rs-badge {{ $combo['status'] === 'WON' ? 'is-win' : ($combo['status'] === 'LOST' ? 'is-loss' : '') }}">{{ $combo['status_label'] }}</span>
                                </span>
                            </summary>
                            <div class="rs-combo-table">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Match</th>
                                            <th>Score</th>
                                            <th>Pronostic du modèle</th>
                                            <th>Probabilité</th>
                                            <th>Verdict</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($combo['legs'] as $leg)
                                            <tr>
                                                <td>
                                                    {{ $leg['match_label'] }}
                                                    <small>{{ $leg['league'] }}@if($leg['kickoff'] !== '') · {{ $leg['kickoff'] }}@endif</small>
                                                </td>
                                                <td class="rs-mono">{{ $leg['score'] ?? '—' }}</td>
                                                <td>{{ $leg['label'] }}</td>
                                                <td class="rs-mono">{{ $leg['probability'] !== null ? number_format($leg['probability'] * 100, 1).' %' : '—' }}</td>
                                                <td>
                                                    <span class="rs-badge {{ $leg['outcome'] === 'WON' ? 'is-win' : ($leg['outcome'] === 'LOST' ? 'is-loss' : '') }}">{{ $leg['verdict_label'] }}</span>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="rs-register" aria-label="Résultats des rencontres">
            <div class="rs-labels" aria-hidden="true">
                <span>Date</span>
                <span>Rencontre</span>
                <span>Verdict</span>
            </div>

            @forelse($results as $match)
                @php
                    $pred = $match->officialPrediction;
                    $probabilities = $pred ? ['home' => (float) $pred->prob_home, 'draw' => (float) $pred->prob_draw, 'away' => (float) $pred->prob_away] : [];
                    $actual = $match->home_score === $match->away_score ? 'draw' : ($match->home_score > $match->away_score ? 'home' : 'away');
                    // Le verdict vient du règlement du marché réellement publié.
                    // Juger toutes les rencontres avec l'argmax 1N2 affichait
                    // « correct » sur des sélections cartons/corners perdues.
                    $settled = $pred?->evaluations->firstWhere('market_key', 'published');
                    $correct = null;
                    if ($settled && in_array($settled->status, ['WON', 'LOST'], true)) {
                        $correct = $settled->status === 'WON';
                    } elseif ($pred && in_array((string) $pred->published_market, ['1N2', '1x2'], true) && $probabilities) {
                        $correct = collect($probabilities)->sortDesc()->keys()->first() === $actual;
                    }
                    // Un marché secondaire reste sans verdict quand la donnée manque
                    // (corners ou cartons non fournis) : « Analysé » laissait croire
                    // à une abstention du modèle au lieu d'une donnée absente.
                    $missingDataLabel = null;
                    if ($correct === null && $pred) {
                        $publishedMarket = (string) $pred->published_market;
                        if (\App\Services\Prediction\MarketNormalizationService::isCornersMarket($publishedMarket)) {
                            $missingDataLabel = 'Corners indisponibles';
                        } elseif (\App\Services\Prediction\MarketNormalizationService::isCardsMarket($publishedMarket)) {
                            $missingDataLabel = 'Cartons indisponibles';
                        } elseif (\App\Services\Prediction\MarketNormalizationService::isShotsMarket($publishedMarket)) {
                            $missingDataLabel = 'Tirs indisponibles';
                        }
                    }
                    // Une sélection publiée mais pas encore réglée n'est pas une
                    // absence de sélection : le badge doit le dire, sinon la page
                    // affiche « sans sélection » alors qu'un pronostic existe.
                    $hasPublishedPick = $pred !== null
                        && filled($pred->published_market)
                        && filled($pred->published_selection);
                    // Une rencontre jamais pronostiquée n'a pas été « analysée » :
                    // le libellé doit le dire sans laisser croire à un verdict.
                    $badgeLabel = $correct === true ? 'Pronostic correct'
                        : ($correct === false ? 'À revoir'
                        : ($missingDataLabel ?? ($pred === null
                            ? 'Aucun pronostic'
                            : ($pred->is_abstained ? 'Abstention'
                            : ($hasPublishedPick ? 'Verdict en attente' : 'Sans sélection')))));
                    $badgeTitle = $missingDataLabel
                        ? "Pronostic sur un marché secondaire : la donnée nécessaire au règlement n'est pas disponible."
                        : match (true) {
                            $pred === null && $correct === null => "Aucun pronostic officiel n'a été enregistré pour cette rencontre.",
                            $correct === null && $pred->is_abstained => "Le moteur s'est abstenu : aucune sélection n'a été publiée.",
                            $correct === null && $hasPublishedPick => "Une sélection a été publiée, mais son règlement n'est pas encore enregistré. La tâche de règlement passe toutes les 10 minutes.",
                            $correct === null && $pred !== null => "Aucune sélection n'a été publiée pour cette rencontre.",
                            default => null,
                        };
                    // Un rejeu est un pronostic reconstitué après coup : il est
                    // annoncé comme tel et reste hors des statistiques officielles.
                    $replay = $pred === null ? $match->replayPrediction : null;
                    if ($replay) {
                        $badgeLabel = $replay->verdictLabel();
                        $badgeTitle = 'Pronostic reconstitué après le coup d\'envoi (rejeu) : il ne compte pas dans les statistiques officielles.';
                    }
                @endphp
                <a href="{{ route('matches.show', $match->id) }}" class="rs-row">
                    <div class="rs-when">
                        <span class="rs-date">{{ $match->match_date_utc->timezone('Africa/Douala')->format('d M Y') }}</span>
                        <span class="rs-time">{{ $match->match_date_utc->timezone('Africa/Douala')->format('H:i') }}</span>
                        <span class="rs-league">{{ $match->league->name ?? 'Football' }}</span>
                    </div>
                    <div class="rs-match">
                        <p class="rs-teams">
                            <strong>{{ $match->homeTeam->name }}</strong>
                            <b class="rs-score">{{ $match->home_score }}–{{ $match->away_score }}</b>
                            <strong>{{ $match->awayTeam->name }}</strong>
                        </p>
                    </div>
                    <div class="rs-verdict">
                        <span class="rs-badge {{ $correct === true ? 'is-win' : ($correct === false ? 'is-loss' : '') }}"
                            @if($badgeTitle) title="{{ $badgeTitle }}" @endif>{{ $badgeLabel }}</span>
                    </div>
                </a>
            @empty
                <div class="rs-empty">
                    <h3>Aucun résultat ne correspond à ces filtres</h3>
                    <p>Modifiez la date ou la ligue, ou réinitialisez les filtres pour revoir tout l’historique.</p>
                </div>
            @endforelse
        </section>

        @if($results->hasPages())
            <div class="rs-pagination">
                {{ $results->links() }}
            </div>
        @endif
    </div>

    {{-- L'actualisation attend la fin d'une interaction pour ne pas fermer un
         détail ouvert, effacer un filtre ou déplacer la lecture en cours. --}}
    <script>
        window.setInterval(() => {
            const editing = ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName);
            const filters = document.querySelector('.rs-filters');
            const filtersChanged = filters && Array.from(filters.querySelectorAll('input, select, textarea'))
                .some(field => field.value !== field.defaultValue);
            const dialogOpen = document.querySelector('[role="dialog"]:not([hidden]):not([aria-hidden="true"])');
            const main = document.querySelector('main');
            const readingPosition = main && main.scrollTop > 0;
            const detailOpen = document.querySelector('details[open]');

            if (
                document.visibilityState === 'visible'
                && !editing
                && !filtersChanged
                && !dialogOpen
                && !readingPosition
                && !detailOpen
            ) {
                window.location.reload();
            }
        }, 60000);
    </script>
</x-app-layout>
