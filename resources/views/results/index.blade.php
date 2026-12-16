<x-app-layout>
    <div class="section-heading page-heading"><div><span class="eyebrow">HISTORIQUE</span><h1>Résultats des pronostics</h1><p>Un suivi transparent des matchs analysés par PronoIA.</p></div></div>

    <form method="GET" class="filter-bar">
        <label>Date <input type="date" name="date" value="{{ request('date') }}"></label>
        <label>Ligue <input type="text" name="league" value="{{ request('league') }}" placeholder="Ex. Premier League"></label>
        <button class="secondary-btn" type="submit">Filtrer</button>
        @if(request()->hasAny(['date', 'league']))<a href="{{ route('results') }}" class="text-link">Réinitialiser</a>@endif
    </form>

    @php
        $comboStats = $bigParlays['stats'];
    @endphp
    {{-- Historique des gros combinés : uniquement en tête de liste, pour ne pas
         le répéter à l'identique sur chaque page de résultats. --}}
    @if($results->onFirstPage() && $bigParlays['combos']->isNotEmpty())
        <section class="section-block" style="padding-top: 0; padding-bottom: 1.5rem;">
            <div class="section-heading">
                <div>
                    <span class="eyebrow">GROS COMBINÉS</span>
                    <h2>Ce que le modèle annonçait, et ce qui est arrivé</h2>
                    <p>Chaque gros combiné est rejoué sélection par sélection. Les marchés qu'un score final ne tranche pas (mi-temps, corners, cartons, lignes asiatiques) restent « sans verdict » plutôt que d'être devinés.</p>
                </div>
                <span class="big-parlay-meta">{{ $comboStats['legs_won'] }} / {{ $comboStats['legs_settled'] }} sélections gagnantes</span>
            </div>

            @if($comboStats['legs_total'] > 0)
                <div class="empty-card" style="display: flex; flex-wrap: wrap; gap: 1.75rem; margin-bottom: .85rem;">
                    <div><small style="opacity: .7;">Sélections réglées</small><div class="mono">{{ $comboStats['legs_settled'] }} / {{ $comboStats['legs_total'] }}</div></div>
                    <div><small style="opacity: .7;">Gagnées</small><div class="mono">{{ $comboStats['legs_won'] }}</div></div>
                    <div><small style="opacity: .7;">Perdues</small><div class="mono">{{ $comboStats['legs_lost'] }}</div></div>
                    <div><small style="opacity: .7;">Taux de réussite</small><div class="mono">{{ $comboStats['hit_rate'] !== null ? number_format($comboStats['hit_rate'] * 100, 1).' %' : '—' }}</div></div>
                    <div><small style="opacity: .7;">Combinés gagnés</small><div class="mono">{{ $comboStats['combos_won'] }} / {{ $comboStats['combos_total'] }}</div></div>
                </div>
            @endif

            @foreach($bigParlays['combos'] as $combo)
                <details class="empty-card" style="margin-bottom: .6rem;">
                    <summary style="cursor: pointer; display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; justify-content: space-between;">
                        <strong>{{ $combo['date'] }} · {{ $combo['title'] }}</strong>
                        <span class="mono" style="display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center;">
                            <span>{{ $combo['legs_won'] }}/{{ $combo['legs_settled'] }} gagnées</span>
                            @if($combo['odds'] !== null)<span>cote {{ number_format($combo['odds'], 2) }}</span>@endif
                            @if($combo['probability'] !== null)<span>p. modèle {{ number_format($combo['probability'] * 100, 1) }} %</span>@endif
                            <span class="result-badge {{ $combo['status'] === 'WON' ? 'result-win' : ($combo['status'] === 'LOST' ? 'result-loss' : '') }}">{{ $combo['status_label'] }}</span>
                        </span>
                    </summary>
                    <div style="overflow-x: auto; margin-top: .75rem;">
                        <table style="width: 100%; border-collapse: collapse; font-size: .85rem;">
                            <thead>
                                <tr style="text-align: left; opacity: .65;">
                                    <th style="padding: .3rem .5rem;">Match</th>
                                    <th style="padding: .3rem .5rem;">Score</th>
                                    <th style="padding: .3rem .5rem;">Pronostic du modèle</th>
                                    <th style="padding: .3rem .5rem;">Probabilité</th>
                                    <th style="padding: .3rem .5rem;">Verdict</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($combo['legs'] as $leg)
                                    <tr style="border-top: 1px solid rgba(255,255,255,.08);">
                                        <td style="padding: .35rem .5rem;">
                                            {{ $leg['match_label'] }}
                                            <br><small style="opacity: .6;">{{ $leg['league'] }}@if($leg['kickoff'] !== '') · {{ $leg['kickoff'] }}@endif</small>
                                        </td>
                                        <td class="mono" style="padding: .35rem .5rem;">{{ $leg['score'] ?? '—' }}</td>
                                        <td style="padding: .35rem .5rem;">{{ $leg['label'] }}</td>
                                        <td class="mono" style="padding: .35rem .5rem;">{{ $leg['probability'] !== null ? number_format($leg['probability'] * 100, 1).' %' : '—' }}</td>
                                        <td style="padding: .35rem .5rem;">
                                            <span class="result-badge {{ $leg['outcome'] === 'WON' ? 'result-win' : ($leg['outcome'] === 'LOST' ? 'result-loss' : '') }}">{{ $leg['verdict_label'] }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endforeach
        </section>
    @endif

    <div class="result-list result-list-large">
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
            <a href="{{ route('matches.show', $match->id) }}" class="result-row result-row-card">
                <span>{{ $match->match_date_utc->timezone('Africa/Douala')->format('d M Y · H:i') }}<small>{{ $match->league->name ?? 'Football' }}</small></span>
                <strong>{{ $match->homeTeam->name }} <b>{{ $match->home_score }}–{{ $match->away_score }}</b> {{ $match->awayTeam->name }}</strong>
                <span class="result-badge {{ $correct === true ? 'result-win' : ($correct === false ? 'result-loss' : '') }}" @if($badgeTitle) title="{{ $badgeTitle }}" @endif>{{ $badgeLabel }}</span>
            </a>
        @empty
            <div class="empty-card">Aucun résultat ne correspond à ces filtres.</div>
        @endforelse
    </div>

    <div class="pagination-wrap">{{ $results->links() }}</div>

    {{-- La page reste souvent ouverte pendant les journées de match : un
         rafraîchissement silencieux évite d'afficher un historique figé de la
         veille. Il est suspendu pendant la saisie d'un filtre. --}}
    <script>
        window.setInterval(() => {
            const editing = ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName);
            if (document.visibilityState === 'visible' && !editing) {
                window.location.reload();
            }
        }, 60000);
    </script>
</x-app-layout>
