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

    <section class="hero-card" aria-label="Tableau de Bord Analytique">
        <div>
            <span class="eyebrow">PRONO IA · ANALYSE FOOTBALL</span>
            <p>Des recommandations claires, des probabilités lisibles et une explication simple pour chaque rencontre.</p>
        </div>
        <a href="#today-picks" class="primary-btn">Voir les pronostics <span>↓</span></a>
    </section>

    <section class="stats-strip">
        <div><strong>{{ $pickCount + $liveFlashPickCount }}</strong><span>PRONOSTICS DISPONIBLES</span></div>
        <div><strong>{{ $upcomingCount }}</strong><span>MATCHS À VENIR</span></div>
        <div><strong>{{ $predictedMatches }}</strong><span>ANALYSES RÉALISÉES</span></div>
        <div><strong>24/7</strong><span>DONNÉES ACTUALISÉES</span></div>
    </section>

    <!-- Barre d'état & Contexte Opérationnel (Africa/Douala) -->
    <div class="flex flex-wrap items-center justify-between gap-2 p-2.5 rounded bg-card border border-line text-xs text-ink-muted mono">
        <div class="flex items-center gap-2">
            <span class="w-2 h-2 rounded-full bg-success"></span>
            <span>Moteur : <strong class="text-success">{{ $championModel?->version_name ?? 'Dixon-Coles M3' }}</strong></span>
            <span class="text-line">|</span>
            <span>Fuseau : <strong class="text-ink">Africa/Douala (WAT)</strong></span>
        </div>
        <div class="flex items-center gap-3">
            @if($lastSyncFormatted)
                <span>Dernière synchro : <strong class="text-ink">{{ $lastSyncFormatted }}</strong></span>
            @endif
        </div>
    </div>

    <!-- Notification intelligente de trêve ou de faible volume aujourd'hui -->
    @if($upcomingCount > 0 && ! $todayHasMatches && ($upcomingMatches->isNotEmpty() && $upcomingMatches->first()->match_date_utc->timezone('Africa/Douala')->isAfter(now('Africa/Douala')->endOfDay())))
        <div class="p-3.5 rounded bg-panel border border-bronze/40 text-xs text-ink-muted flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <div class="flex items-center gap-2.5">
                <span class="w-2.5 h-2.5 rounded-full bg-bronze shrink-0 animate-pulse"></span>
                <span><strong>Calendrier :</strong> Pause ou trêve en cours aujourd'hui. Reprise officielle le <strong class="text-ink">{{ $upcomingMatches->first()->match_date_utc->timezone('Africa/Douala')->translatedFormat('l d F Y à H:i') }}</strong> ({{ $upcomingCount }} rencontres programmées).</span>
            </div>
            <a href="{{ route('matches.index') }}" class="text-bronze hover:underline font-bold shrink-0 mono">
                Consulter les matchs programmés →
            </a>
        </div>
    @endif

    <!-- Propositions de combinés — Section toujours visible -->
    <section class="section-block" id="daily-parlays">
        <div class="section-heading">
            <div>
                <span class="eyebrow">PROPOSITIONS DE COMBINÉS</span>
                <h2>Propositions de combinés</h2>
                <p>Combinaisons calculées mathématiquement (probabilité conjointe, estimation réaliste du risque et valeur attendue).</p>
            </div>
            <a href="{{ route('parlays.index') }}" class="text-link">Gérer &amp; régénérer →</a>
        </div>

        @if($dailyParlays->isNotEmpty())
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @foreach($dailyParlays->take(3) as $parlay)
                    <div class="p-4 rounded-xl bg-card border border-line hover:border-bronze/60 transition-colors flex flex-col justify-between space-y-3.5">
                        <div class="space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-line/60">
                                <span class="px-2.5 py-0.5 rounded text-[10px] font-bold uppercase tracking-wider mono {{ $parlay->risk_level === 'MODERE' ? 'bg-success/20 text-success border border-success/40' : ($parlay->risk_level === 'EQUILIBRE' ? 'bg-bronze/20 text-bronze border border-bronze/40' : 'bg-danger/20 text-danger border border-danger/40') }}">
                                    {{ $parlay->risk_level === 'MODERE' ? 'MODÉRÉ' : ($parlay->risk_level === 'EQUILIBRE' ? 'ÉQUILIBRÉ' : 'AUDACIEUX') }}
                                </span>
                                <span class="text-xs font-bold mono text-ink bg-canvas px-2.5 py-1 rounded border border-line/50">
                                    Cote : <span class="text-bronze">x{{ number_format($parlay->combined_odds, 2) }}</span>
                                </span>
                            </div>

                            <div class="font-bold text-sm text-ink leading-snug">
                                {{ $parlay->title }}
                            </div>

                            <div class="grid grid-cols-2 gap-2 py-2 px-3 rounded-lg bg-canvas mono text-xs border border-line/40">
                                <div>
                                    <span class="text-[10px] text-ink-muted uppercase tracking-wider block">Chances</span>
                                    <strong class="text-success text-sm">{{ round($parlay->combined_prob * 100, 1) }}%</strong>
                                </div>
                                <div class="text-right">
                                    <span class="text-[10px] text-ink-muted uppercase tracking-wider block">Risque</span>
                                    <strong class="text-bronze text-sm">{{ $parlay->risk_score }}/10</strong>
                                </div>
                            </div>

                            <div class="space-y-1.5 pt-1">
                                <div class="text-[10px] font-semibold text-ink-muted uppercase tracking-wider mono mb-1">
                                    Sélections incluses :
                                </div>
                                <ul class="space-y-2">
                                    @foreach(array_slice($parlay->selections_json, 0, 3) as $sel)
                                        <li class="p-2 rounded-lg bg-canvas border border-element flex items-center justify-between gap-2.5">
                                            <div class="min-w-0 flex-1">
                                                <div class="text-[11px] font-medium text-ink truncate">
                                                    {{ $sel['match_label'] ?? '' }}
                                                </div>
                                                <div class="text-[10px] text-success font-semibold truncate mt-0.5">
                                                    {{ $sel['selection_label'] ?? '' }}
                                                </div>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <div class="mono text-xs font-bold text-bronze">
                                                    {{ number_format($sel['odds'], 2) }}
                                                </div>
                                                <div class="mono text-[10px] text-ink-muted">
                                                    {{ $sel['model_prob_pct'] }}%
                                                </div>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                                @if(count($parlay->selections_json) > 3)
                                    <div class="text-center text-[10px] text-ink-muted mono pt-0.5">
                                        +{{ count($parlay->selections_json) - 3 }} autre(s) sélection(s)
                                    </div>
                                @endif
                            </div>
                        </div>

                        <a href="{{ route('parlays.show', $parlay->id) }}" class="w-full text-center py-2.5 rounded-lg bg-element hover:bg-line-soft border border-line hover:border-bronze/50 text-xs font-semibold text-ink transition-colors mono mt-2">
                            Voir la fiche détaillée →
                        </a>
                    </div>
                @endforeach
            </div>
        @else
            <div class="p-6 rounded-xl bg-card border border-line flex flex-col items-center justify-center text-center space-y-3">
                <div class="w-10 h-10 rounded-full bg-element flex items-center justify-center text-ink-muted">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-ink">Aucun combiné n'a encore été généré pour aujourd'hui</h3>
                    <p class="text-xs text-ink-muted mt-1 max-w-md">
                        Les combinés sont automatiquement construits dès que des prédictions multimarchés fiables sont disponibles.
                    </p>
                </div>
                <a href="{{ route('parlays.index') }}" class="px-4 py-2 rounded-lg bg-element hover:bg-line-soft border border-line hover:border-bronze/50 text-xs font-semibold text-ink transition-colors mono">
                    Accéder à l'espace combinés &amp; générer →
                </a>
            </div>
        @endif
    </section>

    <!-- Opportunités de Valeur Détectées (EV > 0) -->
    @if(count($edges) > 0)
        <section class="section-block">
            <div class="section-heading">
                <div>
                    <span class="eyebrow">VALEUR ATTENDUE (+EV)</span>
                    <h2>Écarts détectés Modèle vs Marché</h2>
                    <p>Situations où l'estimation du modèle probabiliste dépasse la cote du marché avec une espérance positive.</p>
                </div>
                <a href="{{ route('odds.index') }}" class="text-link">Cotes & simulateur →</a>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach(array_slice($edges, 0, 3) as $edge)
                    <div onclick="openMatchModal({{ $edge['match']->id }})" class="p-3.5 rounded bg-panel border border-line hover:border-success transition-colors cursor-pointer space-y-2">
                        <div class="flex items-center justify-between text-xs gap-2">
                            <span class="font-bold text-ink truncate">{{ $edge['selection'] }}</span>
                            <span class="px-1.5 py-0.5 text-[10px] font-bold rounded uppercase shrink-0 {{ $edge['classification'] === 'robuste' ? 'bg-success/20 text-success border border-success/40' : 'bg-bronze/20 text-bronze border border-bronze/40' }}">
                                {{ $edge['classification'] }}
                            </span>
                        </div>
                        <div class="text-[11px] text-ink-muted flex flex-wrap items-center justify-between gap-1.5 mono">
                            <span>Marché : <strong class="text-ink">{{ $edge['market_odds'] }}</strong></span>
                            <span>Cote juste : <strong class="text-success">{{ $edge['fair_odds'] }}</strong></span>
                            <span class="text-success font-bold">+{{ $edge['ev_pct'] }}% EV</span>
                        </div>
                        <div class="text-[10px] text-ink-muted italic pt-1 border-t border-line/40 truncate flex justify-between items-center">
                            <span>{{ $edge['match']->homeTeam->name }} vs {{ $edge['match']->awayTeam->name }}</span>
                            <span class="text-bronze font-semibold mono">Analyse ↗</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if($systemAlerts->isNotEmpty())
        <section class="section-block" style="padding-top: 1rem; padding-bottom: 0;">
            @foreach($systemAlerts as $alert)
                <div class="empty-card" style="border-color: {{ $alert->severity === 'critical' ? 'var(--color-danger)' : 'var(--color-bronze)' }}; margin-bottom: .6rem;">
                    <strong>{{ $alert->severity === 'critical' ? 'Problème de données' : 'Surveillance' }}</strong>
                    <span>{{ $alert->message }}</span>
                </div>
            @endforeach
        </section>
    @endif

    @if($todayMatches->isNotEmpty())
        <section class="section-block today-matches">
            <div class="section-heading">
                <div>
                    <span class="eyebrow">AUJOURD’HUI · {{ $nowDouala->translatedFormat('l d F') }}</span>
                    <h2>Les matchs du jour</h2>
                    <p>Les rencontres qui ont lieu aujourd’hui passent en premier : coup d’envoi, pronostic et cotes, avant les journées suivantes.</p>
                </div>
                <span class="today-badge">{{ count($todayMatches) }} match{{ count($todayMatches) > 1 ? 's' : '' }} aujourd’hui</span>
            </div>

            <div class="pick-grid">
                @foreach($todayMatches as $match)
                    @php
                        $pred = $match->officialPrediction;
                        $kickoff = $match->match_date_utc->timezone('Africa/Douala');
                        $kickoffPassed = $kickoff->isBefore($nowDouala);
                        $todayPick = $todayPicks[$match->id] ?? null;
                        // N'afficher qu'une cote attachée à la sélection publiée.
                        $pickOdds = $todayPick['odds'] ?? null;
                    @endphp
                    <div role="link" tabindex="0" onclick="openMatchModal({{ $match->id }})" onkeydown="if (event.key === 'Enter') openMatchModal({{ $match->id }})" class="pick-card today-card cursor-pointer">
                        <div class="pick-card-top">
                            <span>{{ $match->league->name ?? 'Football' }}</span>
                            <span>{{ $kickoff->format('H:i') }} WAT · {{ $kickoff->translatedFormat('d M') }}</span>
                        </div>
                        <div class="teams">
                            <strong>{{ $match->homeTeam->name }}</strong><span>vs</span><strong>{{ $match->awayTeam->name }}</strong>
                        </div>

                        <div class="space-y-1 pt-1">
                            @if($match->status === 'FINISHED' && $match->home_score !== null)
                                <div class="pick-verdict">
                                    <span class="lock-dot"></span>
                                    <strong>Score final</strong>
                                    <span class="pick-prob">{{ $match->home_score }} - {{ $match->away_score }}</span>
                                </div>
                            @elseif(in_array($match->status, ['LIVE', 'IN_PLAY', 'PAUSED'], true) && $match->home_score !== null)
                                <div class="pick-verdict">
                                    <span class="lock-dot"></span>
                                    <strong>En direct</strong>
                                    <span class="pick-prob">{{ $match->home_score }} - {{ $match->away_score }}</span>
                                </div>
                            @elseif($kickoffPassed && in_array($match->status, ['SCHEDULED', 'TIMED'], true))
                                <div class="pick-verdict">
                                    <span class="lock-dot"></span>
                                    <strong>Coup d’envoi passé · statut live à confirmer</strong>
                                    <span class="pick-prob">—</span>
                                </div>
                            @endif

                            @if($pred)
                                <div class="flex items-center justify-between gap-1.5">
                                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold uppercase tracking-wider mono bg-success/15 text-success border border-success/30">Pronostic Python</span>
                                    @if($pickOdds)
                                        <span class="mono text-xs font-bold text-bronze">@ {{ number_format((float) $pickOdds, 2) }}</span>
                                    @endif
                                </div>
                                @if($todayPick)
                                    <div class="pick-verdict">
                                        <span class="lock-dot"></span>
                                        <strong>{{ $todayPick['label'] }}</strong>
                                        <span class="pick-prob">{{ round($todayPick['prob'] * 100) }}%</span>
                                    </div>
                                @else
                                    <div class="flex items-center gap-1.5 text-xs mono">
                                        <span class="px-2 py-1 rounded bg-canvas border border-line">1: <strong class="text-success">{{ round($pred->prob_home * 100) }}%</strong></span>
                                        <span class="px-2 py-1 rounded bg-canvas border border-line">N: <strong class="text-ink-muted">{{ round($pred->prob_draw * 100) }}%</strong></span>
                                        <span class="px-2 py-1 rounded bg-canvas border border-line">2: <strong class="text-danger">{{ round($pred->prob_away * 100) }}%</strong></span>
                                    </div>
                                @endif
                            @else
                                <span class="text-xs text-ink-muted mono">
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

                        <div class="pick-footer">
                            <span class="reliability">{{ $todayPick['market'] ?? ($pred ? 'Probabilités 1N2' : ($match->status === 'FINISHED' ? 'Aucun pronostic pré-match' : ($kickoffPassed ? 'Statut live à confirmer' : 'Pronostic en attente'))) }}</span>
                            <span class="score-pill">Aujourd’hui</span>
                        </div>
                        @if($todayPick)
                            <div class="pt-1">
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
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section id="today-picks" class="section-block">
        <div class="section-heading">
            <div><span class="eyebrow">SÉLECTION · 5 JOURS</span><h2>Les matchs à surveiller</h2><p>Chaque pronostic repose sur les estimations du modèle. Les cotes peuvent l’aider à calibrer le résultat, mais ne remplacent jamais son analyse ; une fiabilité limitée est signalée.</p></div>
            <a href="{{ route('matches.index') }}" class="text-link">Tous les matchs →</a>
        </div>

        @if($pickCount > 0)
            @foreach($pickGroups as $risk => $group)
                @if(!empty($dailyPicks[$risk]))
                    <div class="pick-tier {{ $group['class'] }}">
                        <div class="pick-tier-heading">
                            <div><h3>{{ $group['title'] }}</h3><p>{{ $group['subtitle'] }}</p></div>
                            <span>{{ count($dailyPicks[$risk]) }} sélection{{ count($dailyPicks[$risk]) > 1 ? 's' : '' }}</span>
                        </div>
                        <div class="pick-grid">
                            @foreach($dailyPicks[$risk] as $pick)
                                @php $match = $pick['match']; @endphp
                                <div role="link" tabindex="0" onclick="openMatchModal({{ $match->id }})" onkeydown="if (event.key === 'Enter') openMatchModal({{ $match->id }})" class="pick-card cursor-pointer">
                                    <div class="pick-card-top"><span>{{ $match->league->name ?? 'Football' }}</span><span>{{ $match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i') }}</span></div>
                                    <div class="teams"><strong>{{ $match->homeTeam->name }}</strong><span>vs</span><strong>{{ $match->awayTeam->name }}</strong></div>
                                    <!-- Bloc Pronostic Python -->
                                    <div class="space-y-1 pt-1">
                                        <div class="flex items-center justify-between gap-1.5">
                                            <span class="px-1.5 py-0.5 rounded text-[9px] font-bold uppercase tracking-wider mono bg-success/15 text-success border border-success/30">Pronostic Python</span>
                                            @if(!empty($pick['odds']))
                                                <span class="mono text-xs font-bold text-bronze">@ {{ number_format($pick['odds'], 2) }}</span>
                                            @endif
                                        </div>
                                        <div class="pick-verdict">
                                            <span class="lock-dot"></span>
                                            <strong>{{ $pick['label'] }}</strong>
                                            <span class="pick-prob">{{ round($pick['prob'] * 100) }}%</span>
                                        </div>
                                    </div>

                                    <div class="pick-footer"><span class="reliability">{{ $pick['source'] }} · {{ $pick['market'] }}</span><span class="score-pill">{{ $group['title'] }}</span></div>
                                    <div class="pt-1">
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
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        @else
            <div class="empty-card">Aucun pronostic exploitable n’est disponible pour les matchs d’aujourd’hui et des quatre prochains jours.</div>
        @endif
    </section>

    @if($calendarMatches->isNotEmpty())
        <section class="section-block" aria-label="Calendrier des rencontres sans pronostic retenu">
            <div class="section-heading">
                <div>
                    <span class="eyebrow">CALENDRIER · 5 JOURS</span>
                    <h2>Autres rencontres programmées</h2>
                    <p>Ces matchs ne figurent pas dans les sélections proposées ; aucune recommandation n’est ajoutée artificiellement.</p>
                </div>
            </div>
            <div class="divide-y divide-line rounded-lg border border-line bg-card">
                @foreach($calendarMatches as $match)
                    <a href="{{ route('matches.show', $match->id) }}" class="flex flex-col gap-1 px-4 py-3 transition-colors hover:bg-panel sm:flex-row sm:items-center sm:justify-between">
                        <span class="text-sm font-semibold text-ink">
                            {{ $match->homeTeam->name }} <span class="font-normal text-ink-muted">vs</span> {{ $match->awayTeam->name }}
                        </span>
                        <span class="text-xs text-ink-muted mono">
                            {{ $match->league->name ?? 'Football' }} · {{ $match->match_date_utc->timezone('Africa/Douala')->format('d M · H:i') }} WAT · {{ $match->status === 'TIMED' ? 'Horaire à confirmer' : 'Programmé' }}
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($hasLiveMatches)
        <section class="section-block live-flash-section">
            <div class="section-heading">
                <div><span class="eyebrow">PRONO FLASH · EN DIRECT</span><h2>Scénarios pendant le match</h2><p>Projection indépendante des buts restants à partir du score, de la minute et du rythme observé. Ce ne sont pas des cotes live de bookmaker.</p></div>
                <span class="big-parlay-meta">{{ $liveFlashPickCount }} scénario{{ $liveFlashPickCount > 1 ? 's' : '' }}</span>
            </div>
            @if($liveFlashPickCount > 0)
                <div class="pick-grid">
                    @foreach($liveFlashPicks as $pick)
                        @php $match = $pick['match']; @endphp
                        <a href="{{ route('matches.show', $match->id) }}" class="pick-card live-flash-card">
                            <div class="pick-card-top">
                                <span>{{ $match->league->name ?? 'Football' }} · EN DIRECT</span>
                                <span>~{{ $pick['minute'] }}′</span>
                            </div>
                            <div class="teams"><strong>{{ $match->homeTeam->short_name }}</strong><span>{{ $pick['score'] }}</span><strong>{{ $match->awayTeam->short_name }}</strong></div>
                            <div class="pick-verdict"><span class="lock-dot"></span><strong>{{ $pick['label'] }}</strong><span class="pick-prob">{{ round($pick['prob'] * 100) }}%</span></div>
                            <div class="pick-footer"><span class="reliability">{{ $pick['source'] }} · projection du modèle · {{ $pick['market'] }}</span><span class="score-pill">Flash</span></div>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="empty-card">Des matchs sont en direct, mais aucun scénario ne dépasse actuellement les seuils de fiabilité du modèle.</div>
            @endif
        </section>
        <script>window.setTimeout(() => window.location.reload(), 60000);</script>
    @endif

    <section class="section-block big-parlay-section">
        <div class="section-heading">
            <div><span class="eyebrow">SÉLECTION ÉLARGIE</span><h2>Gros combinés</h2><p>Une sélection de 10 matchs réels quand les données le permettent, diversifiée entre championnats et marchés. Une prédiction à fiabilité limitée est signalée, jamais masquée.</p></div>
            <span class="big-parlay-meta">{{ $bigParlayPickCount }} sélections · {{ $bigParlayStatus['validated_predictions'] }}/{{ $bigParlayStatus['future_matches'] }} matchs exploitables</span>
        </div>

        @foreach($bigParlayGroups as $risk => $group)
            @if(count($bigParlayPicks[$risk]) > 0)
                <div class="pick-tier {{ $group['class'] }} big-parlay-tier">
                    <div class="pick-tier-heading">
                        <div><h3>{{ $group['title'] }}</h3><p>{{ $group['subtitle'] }}</p></div>
                        <span>{{ count($bigParlayPicks[$risk]) }} pronostic{{ count($bigParlayPicks[$risk]) > 1 ? 's' : '' }}{{ count($bigParlayPicks[$risk]) < 10 ? ' · moins de 10 actuellement' : '' }} · probabilité conjointe indicative : {{ $bigParlayProbabilities[$risk] * 100 < 0.01 ? 'moins de 0,01 %' : number_format($bigParlayProbabilities[$risk] * 100, 2, ',', '').' %' }}</span>
                    </div>
                    <div class="big-parlay-card">
                        <div class="big-parlay-head"><span>Fiabilité croissante</span><span>{{ collect($bigParlayPicks[$risk])->pluck('league_key')->unique()->count() }} championnat{{ collect($bigParlayPicks[$risk])->pluck('league_key')->unique()->count() > 1 ? 's' : '' }}</span></div>
                        <div class="big-parlay-list">
                            @foreach($bigParlayPicks[$risk] as $index => $pick)
                                @php $match = $pick['match']; @endphp
                                <a href="{{ route('matches.show', $match->id) }}" onclick="openMatchModal({{ $match->id }}); return false;" class="big-parlay-row">
                                    <span class="big-parlay-rank">{{ $index + 1 }}</span>
                                    <span class="big-parlay-match"><small>{{ $match->league->name ?? 'Football' }} · {{ $match->match_date_utc->timezone('Africa/Douala')->format('d/m · H:i') }}</small><strong>{{ $match->homeTeam->short_name }} <i>vs</i> {{ $match->awayTeam->short_name }}</strong></span>
                                    <span class="big-parlay-market">{{ $pick['source'] }} · {{ $pick['market'] }}<strong>{{ $pick['label'] }}</strong></span>
                                    <span class="big-parlay-prob" data-probability="{{ number_format($pick['prob'], 6, '.', '') }}">{{ number_format($pick['prob'] * 100, 1, ',', '') }}%</span>
                                </a>
                            @endforeach
                        </div>
                        <div class="big-parlay-foot">La probabilité conjointe suppose une indépendance approximative entre les matchs. Le risque augmente de la version prudente à la version audacieuse.</div>
                    </div>
                </div>
            @else
                <div class="empty-card">{{ $group['title'] }} : aucune sélection future ne franchit actuellement les seuils du modèle. Aucun choix abstentionniste n’est ajouté artificiellement.</div>
            @endif
        @endforeach
        @if($bigParlayPickCount === 0)
            <div class="empty-card">{{ $bigParlayStatus['future_matches'] }} matchs futurs sont chargés, mais {{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] }} prédiction{{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] > 1 ? 's' : '' }} {{ $bigParlayStatus['official_predictions'] - $bigParlayStatus['validated_predictions'] > 1 ? 'sont' : 'est' }} encore en abstention. La rubrique se remplira automatiquement dès qu’un match franchira les contrôles de qualité et de séparation statistique.</div>
        @endif
    </section>

    <section class="how-section">
        <div><span class="eyebrow">COMMENT ÇA MARCHE</span><h2>Une analyse complète.<br>Une décision claire.</h2></div>
        <div class="how-grid">
            <div><b>01</b><h3>Données fraîches</h3><p>Calendrier, résultats, forme et cotes sont rassemblés avant chaque analyse.</p></div>
            <div><b>02</b><h3>Modèle probabiliste</h3><p>Les probabilités sont calculées avec une estimation Dixon-Coles et un contrôle de qualité.</p></div>
            <div><b>03</b><h3>Détection de valeur</h3><p>Les probabilités du modèle sont comparées au marché lorsqu’une cote est disponible.</p></div>
            <div><b>04</b><h3>Verdict final</h3><p>Le moteur peut s’abstenir quand les données sont trop faibles ou incertaines.</p></div>
        </div>
    </section>

    <section class="section-block">
        <div class="section-heading"><div><span class="eyebrow">RÉSULTATS</span><h2>Les dernières rencontres</h2></div><a href="{{ route('results') }}" class="text-link">Voir tout →</a></div>
        <div class="result-list">
            @forelse($recentFinished->take(6) as $match)
                <a href="{{ route('matches.show', $match->id) }}" onclick="openMatchModal({{ $match->id }}); return false;" class="result-row"><span>{{ $match->league->name ?? 'Football' }}</span><strong>{{ $match->homeTeam->short_name }} <b>{{ $match->home_score }}–{{ $match->away_score }}</b> {{ $match->awayTeam->short_name }}</strong><span>{{ $match->match_date_utc->timezone('Africa/Douala')->format('d/m/Y') }}</span></a>
            @empty
                <div class="empty-card">Les résultats apparaîtront ici après la synchronisation des matchs.</div>
            @endforelse
        </div>
    </section>

    <section class="responsible-note"><strong>À retenir</strong><span>Une probabilité n’est jamais une certitude. PronoIA est un outil d’analyse et ne garantit aucun gain.</span></section>

    {{-- Modal d'Analyse Complète de Match (4 Onglets) --}}
    @include('partials.match-modal')
</x-app-layout>
