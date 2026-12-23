<x-app-layout>
    @php
        $pickGroups = [
            'prudent' => ['title' => 'Les plus sûrs', 'subtitle' => 'Marchés simples et forte probabilité', 'class' => 'pick-tier-prudent'],
            'equilibre' => ['title' => 'Équilibrés', 'subtitle' => 'Un compromis entre probabilité et intérêt', 'class' => 'pick-tier-equilibre'],
            'audacieux' => ['title' => 'Audacieux', 'subtitle' => 'Plus risqués, pour tenter un scénario intéressant', 'class' => 'pick-tier-audacieux'],
        ];
        $bigParlayGroups = [
            'prudent' => ['title' => 'Version prudente', 'subtitle' => 'Marchés de buts et probabilités élevées, sans excès de doubles chances', 'class' => 'pick-tier-prudent'],
            'equilibre' => ['title' => 'Version équilibrée', 'subtitle' => 'Totaux, BTTS, buts par équipe et résultats mesurés', 'class' => 'pick-tier-equilibre'],
            'audacieux' => ['title' => 'Version audacieuse', 'subtitle' => 'Scénarios moins probables mais plausibles, répartis sur plusieurs marchés', 'class' => 'pick-tier-audacieux'],
        ];
        $pickCount = collect($dailyPicks)->flatten(1)->count();
        $pickedMatchIds = collect($dailyPicks)
            ->flatMap(fn (array $picks) => collect($picks)->pluck('match.id'))
            ->all();
        $calendarMatches = $upcomingMatches
            ->reject(fn ($match) => in_array($match->id, $pickedMatchIds, true))
            ->take(6);
        $liveFlashPickCount = count($liveFlashPicks);
        $bigParlayPickCount = collect($bigParlayPicks)->sum(fn ($picks) => count($picks));
    @endphp

    {{-- Hero éditorial + tableau de bord réel --}}
    <section class="hm-hero" aria-label="Présentation de PronoIA">
        <div class="hm-hero-copy">
            <p class="hm-kicker">Analyse football · Douala</p>
            <h1>
                Des probabilités,
                <span class="hm-hero-serif">pas des promesses.</span>
            </h1>
            <p class="hm-hero-deck">
                Des recommandations claires, des probabilités lisibles et une explication simple pour chaque rencontre. Quand les données manquent, le moteur peut s’abstenir.
            </p>
            <div class="hm-hero-actions">
                <a href="{{ $todayMatches->isNotEmpty() ? '#aujourdhui' : '#today-picks' }}" class="hm-btn">
                    Voir les pronostics du jour <span aria-hidden="true">↓</span>
                </a>
                <a href="#methode" class="hm-link-quiet">Comprendre la méthode</a>
            </div>
        </div>

        <aside class="hm-board" aria-label="Chiffres du jour">
            <div class="hm-board-head">
                <span>{{ ucfirst($nowDouala->translatedFormat('l d F Y')) }}</span>
                <span>{{ $nowDouala->format('H:i') }} WAT</span>
            </div>
            <div class="hm-board-top">
                <span class="hm-board-label">Pronostics disponibles</span>
                <strong>{{ $pickCount + $liveFlashPickCount }}</strong>
            </div>
            <dl class="hm-board-list">
                <div>
                    <dt>Matchs à venir</dt>
                    <dd>{{ $upcomingCount }}</dd>
                </div>
                <div>
                    <dt>Analyses réalisées</dt>
                    <dd>{{ $predictedMatches }}</dd>
                </div>
                <div>
                    <dt>Matchs aujourd’hui</dt>
                    <dd>{{ $todayMatches->count() }}</dd>
                </div>
            </dl>
            <div class="hm-board-meta">
                <p><span>Moteur</span><strong>{{ $championModel?->version_name ?? 'Dixon-Coles M3' }}</strong></p>
                <p><span>Fuseau</span><strong>Africa/Douala (WAT)</strong></p>
                @if($lastSyncFormatted)
                    <p><span>Dernière synchro</span><strong>{{ $lastSyncFormatted }}</strong></p>
                @endif
            </div>
        </aside>
    </section>

    <!-- Notification de trêve ou de faible volume aujourd'hui -->
    @if($upcomingCount > 0 && ! $todayHasMatches && ($upcomingMatches->isNotEmpty() && $upcomingMatches->first()->match_date_utc->timezone('Africa/Douala')->isAfter(now('Africa/Douala')->endOfDay())))
        <div class="hm-callout" role="status">
            <strong>Calendrier :</strong>
            Pause ou trêve en cours aujourd’hui. Reprise officielle le
            <strong>{{ $upcomingMatches->first()->match_date_utc->timezone('Africa/Douala')->translatedFormat('l d F Y à H:i') }}</strong>
            ({{ $upcomingCount }} rencontres programmées).
            <a href="{{ route('matches.index') }}">Consulter les matchs programmés →</a>
        </div>
    @endif

    @if($systemAlerts->isNotEmpty())
        <div class="hm-alerts" role="alert">
            @foreach($systemAlerts as $alert)
                <div class="hm-callout hm-callout--alert">
                    <strong>{{ $alert->severity === 'critical' ? 'Problème de données' : 'Surveillance' }} :</strong>
                    {{ $alert->message }}
                </div>
            @endforeach
        </div>
    @endif

    {{-- Matchs du jour : registre de rencontres --}}
    @if($todayMatches->isNotEmpty())
        <section class="hm-section hm-today" id="aujourdhui">
            <div class="hm-section-head">
                <div class="hm-section-heading">
                    <p class="hm-kicker">Aujourd’hui · {{ $nowDouala->translatedFormat('l d F') }}</p>
                    <h2>Les matchs du jour</h2>
                    <p class="hm-section-deck">
                        Les rencontres qui ont lieu aujourd’hui passent en premier : coup d’envoi, pronostic et cotes, avant les journées suivantes.
                    </p>
                </div>
                <div class="hm-section-aside">
                    <span class="hm-count">{{ count($todayMatches) }} match{{ count($todayMatches) > 1 ? 's' : '' }} aujourd’hui</span>
                </div>
            </div>

            <div class="hm-fixtures">
                @foreach($todayMatches as $match)
                    @php
                        $pred = $match->officialPrediction;
                        $kickoff = $match->match_date_utc->timezone('Africa/Douala');
                        $kickoffPassed = $kickoff->isBefore($nowDouala);
                        $todayPick = $todayPicks[$match->id] ?? null;
                        // N'afficher qu'une cote attachée à la sélection publiée.
                        $pickOdds = $todayPick['odds'] ?? null;
                    @endphp
                    <article class="hm-fixture {{ $todayPick ? '' : 'hm-fixture--plain' }}">
                        <div class="hm-fixture-when">
                            <a href="{{ route('matches.show', $match->id) }}" class="hm-fixture-link" onclick="if (typeof openMatchModal === 'function') { event.preventDefault(); openMatchModal({{ $match->id }}); }">
                                <span class="hm-fixture-time">{{ $kickoff->format('H:i') }}</span>
                                <span class="hm-fixture-league">{{ $match->league->name ?? 'Football' }} · {{ $kickoff->translatedFormat('d M') }}</span>
                            </a>
                        </div>

                        <div class="hm-fixture-main">
                            <a href="{{ route('matches.show', $match->id) }}" class="hm-fixture-link" onclick="if (typeof openMatchModal === 'function') { event.preventDefault(); openMatchModal({{ $match->id }}); }">
                                <p class="hm-fixture-teams">
                                    <strong>{{ $match->homeTeam->name }}</strong>
                                    <i>vs</i>
                                    <strong>{{ $match->awayTeam->name }}</strong>
                                </p>
                                <div class="hm-fixture-status">
                                    @if($match->status === 'FINISHED' && $match->home_score !== null)
                                        <p class="hm-fixture-flag">Terminé · {{ $match->home_score }}–{{ $match->away_score }}</p>
                                    @elseif(in_array($match->status, ['LIVE', 'IN_PLAY', 'PAUSED'], true) && $match->home_score !== null)
                                        <p class="hm-fixture-flag hm-fixture-flag--live">En direct · {{ $match->home_score }}–{{ $match->away_score }}</p>
                                    @elseif($kickoffPassed && in_array($match->status, ['SCHEDULED', 'TIMED'], true))
                                        <p class="hm-fixture-flag">Coup d’envoi passé · statut live à confirmer</p>
                                    @endif

                                    @if($pred)
                                        @if($todayPick)
                                            <span class="hm-fixture-market">{{ $todayPick['market'] ?? 'Pronostic' }}</span>
                                            <strong class="hm-fixture-pick">{{ $todayPick['label'] }}</strong>
                                        @else
                                            <span class="hm-one-two">
                                                <span>1 <b>{{ round($pred->prob_home * 100) }}%</b></span>
                                                <span>N <b>{{ round($pred->prob_draw * 100) }}%</b></span>
                                                <span>2 <b>{{ round($pred->prob_away * 100) }}%</b></span>
                                            </span>
                                        @endif
                                    @else
                                        <span class="hm-fixture-note">
                                            @if($match->status === 'FINISHED')
                                                Aucun pronostic pré-match enregistré
                                            @elseif($kickoffPassed)
                                                En attente d’une mise à jour live
                                            @else
                                                Pronostic pas encore généré
                                            @endif
                                        </span>
                                    @endif
                                </div>
                            </a>
                        </div>

                        @if($todayPick)
                            <div class="hm-fixture-side">
                                <div class="hm-prob">
                                    {{ round($todayPick['prob'] * 100) }}%
                                    <small>probabilité</small>
                                </div>
                                @if($pickOdds)
                                    <span class="hm-odds">@ {{ number_format((float) $pickOdds, 2) }}</span>
                                @endif
                                <x-add-to-coupon
                                    :match-id="$match->id"
                                    :match-label="$match->homeTeam->name.' vs '.$match->awayTeam->name"
                                    :league="$match->league->name ?? 'Football'"
                                    :kickoff="$kickoff->format('d M · H:i').' WAT'"
                                    :market="$todayPick['market_key'] ?? ($todayPick['market'] ?? 'Pronostic')"
                                    :selection="$todayPick['selection_key'] ?? ($todayPick['selection'] ?? $todayPick['key'] ?? 'published')"
                                    :label="$todayPick['label'] ?? ''"
                                    :probability="$todayPick['prob'] ?? null"
                                    :odds="$pickOdds"
                                    compact
                                />
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Combinés du jour : bande vert forêt --}}
    <section class="hm-parlays" id="daily-parlays">
        <div class="hm-section-head">
            <div class="hm-section-heading">
                <p class="hm-kicker">Combinés du jour</p>
                <h2>Propositions de combinés</h2>
                <p class="hm-section-deck">
                    Combinaisons calculées mathématiquement (probabilité conjointe, estimation réaliste du risque et valeur attendue).
                </p>
                <x-no-odds-note />
            </div>
            <div class="hm-section-aside">
                <a href="{{ route('parlays.index') }}" class="hm-text-link">Gérer &amp; régénérer <span aria-hidden="true">→</span></a>
            </div>
        </div>

        @if($dailyParlays->isNotEmpty())
            <div class="hm-parlay-grid">
                @foreach($dailyParlays->take(3) as $parlay)
                    @php
                        $riskLabel = $parlay->risk_level === 'MODERE'
                            ? 'Modéré'
                            : ($parlay->risk_level === 'EQUILIBRE' ? 'Équilibré' : 'Audacieux');
                        $riskTone = $parlay->risk_level === 'MODERE'
                            ? 'is-calm'
                            : ($parlay->risk_level === 'EQUILIBRE' ? 'is-balanced' : 'is-bold');
                    @endphp
                    <article class="hm-parlay">
                        <div class="hm-parlay-top">
                            <span class="hm-parlay-risk {{ $riskTone }}">{{ $riskLabel }}</span>
                            <span class="hm-parlay-odds-label">Cote combinée</span>
                        </div>
                        <div class="hm-parlay-odds">×{{ number_format($parlay->combined_odds, 2) }}</div>
                        <h3>{{ $parlay->title }}</h3>

                        <dl class="hm-parlay-metrics">
                            <div>
                                <dt>Chances</dt>
                                <dd>{{ round($parlay->combined_prob * 100, 1) }}%</dd>
                            </div>
                            <div>
                                <dt>Risque</dt>
                                <dd>{{ $parlay->risk_score }}/10</dd>
                            </div>
                        </dl>

                        <ul class="hm-parlay-selections">
                            @foreach(array_slice($parlay->selections_json, 0, 3) as $sel)
                                <li>
                                    <div>
                                        <span class="sel-match">{{ $sel['match_label'] ?? '' }}</span>
                                        <strong class="sel-pick">{{ $sel['selection_label'] ?? '' }}</strong>
                                    </div>
                                    <div class="sel-num">
                                        <span class="sel-odds">{{ number_format($sel['odds'], 2) }}</span>
                                        <span class="sel-prob">{{ $sel['model_prob_pct'] }}%</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                        @if(count($parlay->selections_json) > 3)
                            <p class="hm-parlay-more">+{{ count($parlay->selections_json) - 3 }} autre{{ count($parlay->selections_json) - 3 > 1 ? 's' : '' }} sélection{{ count($parlay->selections_json) - 3 > 1 ? 's' : '' }} incluse{{ count($parlay->selections_json) - 3 > 1 ? 's' : '' }}</p>
                        @endif
                        <a href="{{ route('parlays.show', $parlay->id) }}" class="hm-parlay-link">
                            Voir la fiche détaillée <span aria-hidden="true">→</span>
                        </a>
                    </article>
                @endforeach
            </div>
        @else
            <div class="hm-parlay-empty">
                <h3>Aucun combiné n’a encore été généré pour aujourd’hui</h3>
                <p>Les combinés sont automatiquement construits dès que des prédictions multimarchés fiables sont disponibles.</p>
                <a href="{{ route('parlays.index') }}" class="hm-text-link">Accéder à l’espace combinés &amp; générer <span aria-hidden="true">→</span></a>
            </div>
        @endif
    </section>

    {{-- Écarts de valeur détectés --}}
    @if(count($edges) > 0)
        <section class="hm-section hm-edges">
            <div class="hm-section-head">
                <div class="hm-section-heading">
                    <p class="hm-kicker">Valeur attendue (+EV)</p>
                    <h2>Écarts détectés entre le modèle et le marché</h2>
                    <p class="hm-section-deck">
                        Situations où l’estimation du modèle probabiliste dépasse la cote du marché avec une espérance positive.
                    </p>
                </div>
                <div class="hm-section-aside">
                    <a href="{{ route('odds.index') }}" class="hm-text-link">Cotes &amp; simulateur <span aria-hidden="true">→</span></a>
                </div>
            </div>

            <div class="hm-edges-grid">
                @foreach(array_slice($edges, 0, 3) as $edge)
                    <div role="button" tabindex="0"
                         onclick="openMatchModal({{ $edge['match']->id }})"
                         onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openMatchModal({{ $edge['match']->id }}); }"
                         class="hm-edge">
                        <div class="hm-edge-top">
                            <span class="hm-edge-title">{{ $edge['selection'] }}</span>
                            <span class="hm-edge-class {{ $edge['classification'] === 'robuste' ? '' : 'is-balanced' }}">{{ $edge['classification'] }}</span>
                        </div>
                        <div class="hm-edge-values">
                            <span>Marché <strong>{{ $edge['market_odds'] }}</strong></span>
                            <span>Cote juste <strong>{{ $edge['fair_odds'] }}</strong></span>
                            <span class="is-ev">+{{ $edge['ev_pct'] }}% EV</span>
                        </div>
                        <div class="hm-edge-match">
                            <span>{{ $edge['match']->homeTeam->name }} vs {{ $edge['match']->awayTeam->name }}</span>
                            <span>Ouvrir l’analyse →</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Matchs à surveiller : colonnes par niveau de risque --}}
    <section id="today-picks" class="hm-section hm-watch">
        <div class="hm-section-head">
            <div class="hm-section-heading">
                <p class="hm-kicker">Sélection · 5 jours</p>
                <h2>Les matchs à surveiller</h2>
                <p class="hm-section-deck">
                    Chaque pronostic repose sur les estimations du modèle. Les cotes peuvent l’aider à calibrer le résultat, mais ne remplacent jamais son analyse ; une fiabilité limitée est signalée.
                </p>
            </div>
            <div class="hm-section-aside">
                <a href="{{ route('matches.index') }}" class="hm-text-link">Tous les matchs <span aria-hidden="true">→</span></a>
            </div>
        </div>

        @if($pickCount > 0)
            <div class="hm-watch-grid">
                @foreach($pickGroups as $risk => $group)
                    @if(!empty($dailyPicks[$risk]))
                        <div class="hm-watch-col {{ $group['class'] }}">
                            <div class="hm-watch-head">
                                <div class="hm-watch-head-row">
                                    <h3>{{ $group['title'] }}</h3>
                                    <span>{{ count($dailyPicks[$risk]) }} sélection{{ count($dailyPicks[$risk]) > 1 ? 's' : '' }}</span>
                                </div>
                                <p>{{ $group['subtitle'] }}</p>
                            </div>

                            <div class="hm-watch-list">
                                @foreach($dailyPicks[$risk] as $pick)
                                    @php $match = $pick['match']; @endphp
                                    <article class="hm-watch-item">
                                        <a href="{{ route('matches.show', $match->id) }}" class="hm-watch-item-link" onclick="if (typeof openMatchModal === 'function') { event.preventDefault(); openMatchModal({{ $match->id }}); }">
                                        <div class="hm-watch-meta">
                                            <span>{{ $match->league->name ?? 'Football' }}</span>
                                            <span>{{ $match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i') }}</span>
                                        </div>
                                        <p class="hm-watch-teams">
                                            <strong>{{ $match->homeTeam->name }}</strong>
                                            <i>vs</i>
                                            <strong>{{ $match->awayTeam->name }}</strong>
                                        </p>
                                        <div class="hm-watch-pick">
                                            <div>
                                                <span class="hm-watch-market">{{ $pick['source'] }} · {{ $pick['market'] }}</span>
                                                <strong class="hm-watch-label">{{ $pick['label'] }}</strong>
                                            </div>
                                            <div class="hm-watch-figure">
                                                <strong>{{ round($pick['prob'] * 100) }}%</strong>
                                                @if(!empty($pick['odds']))
                                                    <span>@ {{ number_format($pick['odds'], 2) }}</span>
                                                @endif
                                            </div>
                                        </div>
                                        </a>
                                        <x-add-to-coupon
                                            :match-id="$match->id"
                                            :match-label="$match->homeTeam->name.' vs '.$match->awayTeam->name"
                                            :league="$match->league->name ?? 'Football'"
                                            :kickoff="$match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i').' WAT'"
                                            :market="$pick['market_key'] ?? ($pick['market'] ?? 'Marché')"
                                            :selection="$pick['selection_key'] ?? ($pick['key'] ?? ($pick['market'] ?? 'pick'))"
                                            :label="$pick['label'] ?? ''"
                                            :probability="$pick['prob'] ?? null"
                                            :odds="$pick['odds'] ?? null"
                                            compact
                                        />
                                    </article>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        @else
            <div class="hm-empty">Aucun pronostic exploitable n’est disponible pour les matchs d’aujourd’hui et des quatre prochains jours.</div>
        @endif
    </section>

    {{-- Autres rencontres programmées --}}
    @if($calendarMatches->isNotEmpty())
        <section class="hm-section hm-calendar" aria-label="Calendrier des rencontres sans pronostic retenu">
            <div class="hm-section-head">
                <div class="hm-section-heading">
                    <p class="hm-kicker">Calendrier · 5 jours</p>
                    <h2>Autres rencontres programmées</h2>
                    <p class="hm-section-deck">
                        Ces matchs ne figurent pas dans les sélections proposées ; aucune recommandation n’est ajoutée artificiellement.
                    </p>
                </div>
            </div>

            <div class="hm-calendar-grid">
                @foreach($calendarMatches as $match)
                    <a href="{{ route('matches.show', $match->id) }}" class="hm-calendar-row">
                        <span class="hm-calendar-when">{{ $match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i') }} WAT</span>
                        <span class="hm-calendar-teams">
                            {{ $match->homeTeam->name }} <i>vs</i> {{ $match->awayTeam->name }}
                        </span>
                        <span class="hm-calendar-league">
                            {{ $match->league->name ?? 'Football' }} · {{ $match->status === 'TIMED' ? 'Horaire à confirmer' : 'Programmé' }}
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Scénarios en direct --}}
    @if($hasLiveMatches)
        <section class="hm-section hm-live">
            <div class="hm-section-head">
                <div class="hm-section-heading">
                    <p class="hm-kicker">En direct</p>
                    <h2>Scénarios pendant le match</h2>
                    <p class="hm-section-deck">
                        Projection indépendante des buts restants à partir du score, de la minute et du rythme observé. Ce ne sont pas des cotes live de bookmaker.
                    </p>
                </div>
                <div class="hm-section-aside">
                    <span class="hm-count">{{ $liveFlashPickCount }} scénario{{ $liveFlashPickCount > 1 ? 's' : '' }}</span>
                </div>
            </div>
            @if($liveFlashPickCount > 0)
                <div class="hm-live-grid">
                    @foreach($liveFlashPicks as $pick)
                        @php $match = $pick['match']; @endphp
                        <a href="{{ route('matches.show', $match->id) }}" class="hm-live-item">
                            <div class="hm-live-top">
                                <span>{{ $match->league->name ?? 'Football' }} · en direct</span>
                                <span>~{{ $pick['minute'] }}′</span>
                            </div>
                            <div class="hm-live-score">
                                <strong>{{ $match->homeTeam->short_name }}</strong>
                                <span>{{ $pick['score'] }}</span>
                                <strong>{{ $match->awayTeam->short_name }}</strong>
                            </div>
                            <div class="hm-live-pick">
                                <strong>{{ $pick['label'] }}</strong>
                                <b>{{ round($pick['prob'] * 100) }}%</b>
                            </div>
                            <p class="hm-live-meta">{{ $pick['source'] }} · projection du modèle · {{ $pick['market'] }}</p>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="hm-empty">Des matchs sont en direct, mais aucun scénario ne dépasse actuellement les seuils de fiabilité du modèle.</div>
            @endif
        </section>
        <script>
            window.setTimeout(function refreshLiveDashboard() {
                const main = document.querySelector('main');
                const editing = ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName);
                const interactionOpen = document.querySelector('details[open], [role="dialog"]:not([hidden]):not([aria-hidden="true"])');

                if (
                    document.visibilityState !== 'visible'
                    || editing
                    || interactionOpen
                    || (main && main.scrollTop > 0)
                ) {
                    window.setTimeout(refreshLiveDashboard, 10000);
                    return;
                }

                window.location.reload();
            }, 60000);
        </script>
    @endif

    {{-- Gros combinés : tables de sélection --}}
    <section class="hm-section hm-big">
        <div class="hm-section-head">
            <div class="hm-section-heading">
                <p class="hm-kicker">Sélection élargie</p>
                <h2>Gros combinés</h2>
                <p class="hm-section-deck">
                    Une sélection de 10 matchs réels quand les données le permettent, diversifiée entre championnats et marchés. Une prédiction à fiabilité limitée est signalée, jamais masquée.
                </p>
            </div>
            <div class="hm-section-aside">
                <span class="hm-count">{{ $bigParlayPickCount }} sélections · {{ $bigParlayStatus['validated_predictions'] }}/{{ $bigParlayStatus['future_matches'] }} matchs exploitables</span>
            </div>
        </div>

        @foreach($bigParlayGroups as $risk => $group)
            @if(count($bigParlayPicks[$risk]) > 0)
                <div class="hm-big-tier {{ $group['class'] }}">
                    <div class="hm-big-head">
                        <div>
                            <h3>{{ $group['title'] }}</h3>
                            <p class="hm-big-sub">{{ $group['subtitle'] }}</p>
                        </div>
                        <p class="hm-big-meta">
                            {{ count($bigParlayPicks[$risk]) }} pronostic{{ count($bigParlayPicks[$risk]) > 1 ? 's' : '' }}{{ count($bigParlayPicks[$risk]) < 10 ? ' · moins de 10 actuellement' : '' }}
                            · probabilité conjointe indicative :
                            {{ $bigParlayProbabilities[$risk] * 100 < 0.01 ? 'moins de 0,01 %' : number_format($bigParlayProbabilities[$risk] * 100, 2, ',', '').' %' }}
                        </p>
                    </div>

                    <div class="hm-big-table">
                        <div class="hm-big-labels" aria-hidden="true">
                            <span>#</span>
                            <span>Rencontre</span>
                            <span>Sélection</span>
                            <span>Prob.</span>
                        </div>
                        @foreach($bigParlayPicks[$risk] as $index => $pick)
                            @php $match = $pick['match']; @endphp
                            <a href="{{ route('matches.show', $match->id) }}" onclick="openMatchModal({{ $match->id }}); return false;" class="hm-big-row">
                                <span class="hm-big-rank">{{ str_pad($index + 1, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="hm-big-match">
                                    <small>{{ $match->league->name ?? 'Football' }} · {{ $match->match_date_utc->timezone('Africa/Douala')->format('d/m · H:i') }}</small>
                                    <strong>{{ $match->homeTeam->short_name }} <i>vs</i> {{ $match->awayTeam->short_name }}</strong>
                                </span>
                                <span class="hm-big-market">
                                    <small>{{ $pick['source'] }} · {{ $pick['market'] }}</small>
                                    <strong>{{ $pick['label'] }}</strong>
                                </span>
                                <span class="hm-big-prob" data-probability="{{ number_format($pick['prob'], 6, '.', '') }}">{{ number_format($pick['prob'] * 100, 1, ',', '') }}%</span>
                            </a>
                        @endforeach
                    </div>
                    <p class="hm-big-note">La probabilité conjointe suppose une indépendance approximative entre les matchs. Le risque augmente de la version prudente à la version audacieuse.</p>
                </div>
            @else
                <div class="hm-big-empty">{{ $group['title'] }} : aucune sélection future ne franchit actuellement les seuils du modèle. Aucun choix abstentionniste n’est ajouté artificiellement.</div>
            @endif
        @endforeach
        @if($bigParlayPickCount === 0)
            <div class="hm-big-empty">
                {{ $bigParlayStatus['future_matches'] }} matchs futurs sont chargés, mais {{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] }} prédiction{{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] > 1 ? 's' : '' }} {{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] > 1 ? 'sont' : 'est' }} encore en abstention. La rubrique se remplira automatiquement dès qu’un match franchira les contrôles de qualité et de séparation statistique.
            </div>
        @endif
    </section>

    {{-- Méthode --}}
    <section class="hm-method" id="methode">
        <div class="hm-method-intro">
            <p class="hm-kicker">La méthode</p>
            <h2>Une analyse complète.<span>Une décision claire.</span></h2>
        </div>
        <ol class="hm-steps">
            <li>
                <span class="hm-step-index">01</span>
                <div>
                    <h3>Données fraîches</h3>
                    <p>Calendrier, résultats, forme et cotes sont rassemblés avant chaque analyse.</p>
                </div>
            </li>
            <li>
                <span class="hm-step-index">02</span>
                <div>
                    <h3>Modèle probabiliste</h3>
                    <p>Les probabilités sont calculées avec une estimation Dixon-Coles et un contrôle de qualité.</p>
                </div>
            </li>
            <li>
                <span class="hm-step-index">03</span>
                <div>
                    <h3>Détection de valeur</h3>
                    <p>Les probabilités du modèle sont comparées au marché lorsqu’une cote est disponible.</p>
                </div>
            </li>
            <li>
                <span class="hm-step-index">04</span>
                <div>
                    <h3>Verdict final</h3>
                    <p>Le moteur peut s’abstenir quand les données sont trop faibles ou incertaines.</p>
                </div>
            </li>
        </ol>
    </section>

    {{-- Derniers résultats --}}
    <section class="hm-section hm-results">
        <div class="hm-section-head">
            <div class="hm-section-heading">
                <p class="hm-kicker">Résultats</p>
                <h2>Les dernières rencontres</h2>
            </div>
            <div class="hm-section-aside">
                <a href="{{ route('results') }}" class="hm-text-link">Voir tout <span aria-hidden="true">→</span></a>
            </div>
        </div>
        <div class="hm-results-grid">
            @forelse($recentFinished->take(6) as $match)
                <a href="{{ route('matches.show', $match->id) }}" onclick="openMatchModal({{ $match->id }}); return false;" class="hm-result-row">
                    <span class="hm-result-league">{{ $match->league->name ?? 'Football' }}</span>
                    <strong class="hm-result-score">
                        {{ $match->homeTeam->short_name }}
                        <b>{{ $match->home_score }}–{{ $match->away_score }}</b>
                        {{ $match->awayTeam->short_name }}
                    </strong>
                    <span class="hm-result-date">{{ $match->match_date_utc->timezone('Africa/Douala')->format('d/m/Y') }}</span>
                </a>
            @empty
                <div class="hm-empty">Les résultats apparaîtront ici après la synchronisation des matchs.</div>
            @endforelse
        </div>
    </section>

    <section class="hm-responsible">
        <strong>À retenir</strong>
        <span>Une probabilité n’est jamais une certitude. PronoIA est un outil d’analyse et ne garantit aucun gain.</span>
    </section>

    {{-- Modal d'Analyse Complète de Match (4 Onglets) --}}
    @push('modals')
        @include('partials.match-modal')
    @endpush
</x-app-layout>
