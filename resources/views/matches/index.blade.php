<x-app-layout>
    <div class="mc-page">
        <header class="mc-masthead">
            <div class="mc-masthead-copy">
                <p class="hm-kicker">Calendrier · Africa/Douala</p>
                <h1>Matchs <span class="mc-serif">&amp; calendrier</span></h1>
                <p class="mc-deck">
                    Rencontres réelles synchronisées depuis football-data.org et les autres sources configurées.
                    Horaires affichés en <strong>Africa/Douala (WAT / UTC+1)</strong>.
                </p>
            </div>
            <aside class="mc-masthead-meta" aria-label="État du calendrier">
                <dl class="mc-meta-list">
                    <div>
                        <dt>Rencontres affichées</dt>
                        <dd>{{ $matches->total() }}</dd>
                    </div>
                    @if($lastSyncFormatted)
                        <div>
                            <dt>Dernière synchro</dt>
                            <dd class="mc-meta-date">{{ $lastSyncFormatted }}</dd>
                        </div>
                    @endif
                </dl>
                <p class="mc-live-source">Scores en direct : ESPN · <a href="https://sportscore.com/" rel="dofollow noopener" target="_blank" title="Sports data by SportScore">Powered by SportScore</a> · rafraîchis toutes les 30 s</p>
            </aside>
        </header>

        <nav class="mc-tabs" aria-label="Périodes">
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'today'])) }}"
               class="mc-tab {{ $dateFilter === 'today' ? 'is-active' : '' }}">
                <span>Aujourd’hui</span>
                <b>{{ $counts['today'] }}</b>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'tomorrow'])) }}"
               class="mc-tab {{ $dateFilter === 'tomorrow' ? 'is-active' : '' }}">
                <span>Demain</span>
                <b>{{ $counts['tomorrow'] }}</b>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'upcoming'])) }}"
               class="mc-tab {{ $dateFilter === 'upcoming' ? 'is-active' : '' }}">
                <span>À venir</span>
                <b>{{ $counts['upcoming'] }}</b>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'live'])) }}"
               class="mc-tab mc-tab--live {{ $dateFilter === 'live' ? 'is-active' : '' }}">
                <span class="mc-live-dot" aria-hidden="true"></span>
                <span>En direct</span>
                <b>{{ $counts['live'] }}</b>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'finished'])) }}"
               class="mc-tab {{ $dateFilter === 'finished' ? 'is-active' : '' }}">
                <span>Terminés</span>
                <b>{{ $counts['finished'] }}</b>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'all'])) }}"
               class="mc-tab {{ $dateFilter === 'all' ? 'is-active' : '' }}">
                <span>Tous</span>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['reliable' => 1])) }}"
               class="mc-tab mc-tab--reliable {{ request()->boolean('reliable') ? 'is-active' : '' }}">
                <span>Fiables uniquement</span>
                <b>{{ $reliableCount }}</b>
            </a>
        </nav>

        <form method="GET" action="{{ route('matches.index') }}" class="mc-filters">
            <input type="hidden" name="date_filter" value="{{ $dateFilter }}">

            <div class="mc-field">
                <label for="mc-league">Championnat</label>
                <select id="mc-league" name="league_id">
                    <option value="">Tous les championnats</option>
                    @foreach($leagues as $league)
                        <option value="{{ $league->id }}" {{ request('league_id') == $league->id ? 'selected' : '' }}>
                            {{ $league->name }} ({{ $league->country }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="mc-field">
                <label for="mc-search">Recherche équipe</label>
                <input id="mc-search" type="text" name="search" value="{{ request('search') }}" placeholder="Ex. Arsenal, Real Madrid, PSG…">
            </div>

            <div class="mc-field">
                <label for="mc-sort">Tri chronologique</label>
                <select id="mc-sort" name="sort">
                    <option value="date_asc" {{ request('sort', 'date_asc') === 'date_asc' ? 'selected' : '' }}>Chronologique (croissant)</option>
                    <option value="date_desc" {{ request('sort') === 'date_desc' ? 'selected' : '' }}>Antéchronologique (décroissant)</option>
                </select>
            </div>

            <div class="mc-filter-actions">
                <button type="submit" class="hm-btn">Filtrer</button>
                <a href="{{ route('matches.index', ['date_filter' => $dateFilter]) }}" class="mc-reset">Réinitialiser</a>
            </div>
        </form>

        <section class="mc-register" aria-label="Liste des rencontres">
            <div class="mc-labels" aria-hidden="true">
                <span>Heure</span>
                <span>Rencontre</span>
                <span>Statut / score</span>
                <span>1 · N · 2</span>
                <span>Score probable</span>
                <span>Qualité</span>
                <span>Action</span>
            </div>

            @forelse($matches as $m)
                @php
                    $p = $m->officialPrediction;
                    $mDateWat = $m->match_date_utc->timezone('Africa/Douala');
                    $pick = $publishedPicks[$m->id] ?? null;
                    $isLive = in_array($m->status, ['LIVE', 'IN_PLAY', 'PAUSED'], true);
                    $originLabel = $p
                        ? ($p->is_abstained ? 'Données limitées' : ($p->prediction_origin === 'AI_ESTIMATE' ? 'Analyse IA' : ($p->prediction_origin === 'AI_ASSISTED_PYTHON' ? 'Hybride' : 'Statistiques Python')))
                        : null;
                @endphp
                <article class="mc-match" data-match-id="{{ $m->id }}" role="button" tabindex="0"
                    onclick="openMatchModal({{ $m->id }})"
                    onkeydown="if (event.key === 'Enter') { openMatchModal({{ $m->id }}); }">
                    <div class="mc-when">
                        <span class="mc-time">{{ $mDateWat->format('H:i') }}</span>
                        <span class="mc-date">{{ $mDateWat->translatedFormat('d M Y') }}</span>
                        <span class="mc-league">{{ $m->league->name }}</span>
                    </div>

                    <div class="mc-teams">
                        <p class="mc-teams-line">
                            <strong>{{ $m->homeTeam->name }}</strong>
                            <i>vs</i>
                            <strong>{{ $m->awayTeam->name }}</strong>
                        </p>
                        @if($p)
                            <p class="mc-xg">
                                Buts attendus
                                <b>{{ $p->home_lambda !== null ? number_format((float) $p->home_lambda, 2) : '—' }}</b>
                                <span>–</span>
                                <b>{{ $p->away_lambda !== null ? number_format((float) $p->away_lambda, 2) : '—' }}</b>
                            </p>
                            <p class="mc-origin">{{ $originLabel }}</p>
                        @elseif($m->analysis_status)
                            <p class="mc-origin">{{ str_replace('_', ' ', $m->analysis_status) }}</p>
                        @endif
                    </div>

                    <div class="mc-status" data-live-score>
                        @if($m->status === 'FINISHED' && $m->home_score !== null && $m->away_score !== null)
                            <span class="mc-score mc-score--finished">{{ $m->home_score }}–{{ $m->away_score }}</span>
                        @elseif($isLive)
                            <span class="mc-score mc-score--live">DIRECT {{ $m->home_score ?? 0 }}–{{ $m->away_score ?? 0 }}</span>
                        @elseif($m->status === 'POSTPONED')
                            <span class="mc-score mc-score--muted">Reporté</span>
                        @elseif($m->status === 'CANCELLED')
                            <span class="mc-score mc-score--muted">Annulé</span>
                        @elseif($m->status === 'TIMED')
                            <span class="mc-score mc-score--upcoming">Horaire à confirmer</span>
                        @else
                            <span class="mc-score mc-score--upcoming">À venir</span>
                        @endif
                    </div>

                    <div class="mc-probs">
                        @if($p)
                            <span class="mc-prob mc-prob--home" title="Victoire domicile">{{ round($p->prob_home * 100) }}<small>%</small></span>
                            <span class="mc-prob mc-prob--draw" title="Nul">{{ round($p->prob_draw * 100) }}<small>%</small></span>
                            <span class="mc-prob mc-prob--away" title="Victoire extérieur">{{ round($p->prob_away * 100) }}<small>%</small></span>
                        @else
                            <span class="mc-muted">Calcul automatique</span>
                        @endif
                    </div>

                    <div class="mc-scoreline">
                        @if($p && !empty($p->top_scores_json[0]['score']))
                            <strong>{{ $p->top_scores_json[0]['score'] }}</strong>
                            <small>{{ round($p->top_scores_json[0]['p'] * 100) }} %</small>
                        @else
                            <span class="mc-muted">—</span>
                        @endif
                    </div>

                    <div class="mc-quality">
                        <span class="mc-quality-badge {{ $m->quality_score >= 80 ? 'is-good' : '' }}">
                            {{ round($m->quality_score) }}<small>/100</small>
                        </span>
                    </div>

                    <div class="mc-actions" onclick="event.stopPropagation()">
                        <button type="button" class="mc-open" onclick="openMatchModal({{ $m->id }})">
                            Analyse <span aria-hidden="true">→</span>
                        </button>
                        @if($pick)
                            <x-add-to-coupon
                                :match-id="$m->id"
                                :match-label="$m->homeTeam->name.' vs '.$m->awayTeam->name"
                                :league="$m->league->name ?? ''"
                                :kickoff="$mDateWat->format('d M · H:i').' WAT'"
                                :market="$pick['market'] ?? 'Pronostic'"
                                :selection="$pick['selection'] ?? 'published'"
                                :label="$pick['label'] ?? ''"
                                :probability="$pick['probability'] ?? null"
                                :odds="$pick['odds'] ?? null"
                                compact
                            />
                        @endif
                    </div>
                </article>
            @empty
                <div class="mc-empty">
                    <h3>{{ request()->boolean('reliable') ? 'Aucune prédiction finale validée actuellement' : 'Aucune rencontre disponible pour ce filtre' }}</h3>
                    <p>
                        {{ request()->boolean('reliable')
                            ? 'Le modèle s’abstient lorsqu’il ne dispose pas d’un signal suffisamment solide. Aucun choix n’est ajouté artificiellement.'
                            : 'PronoIA affiche exclusivement les données officielles des compétitions configurées, sans inventer de calendrier fictif.' }}
                    </p>
                </div>
            @endforelse
        </section>

        @if($matches->hasPages())
            <div class="mc-pagination">
                {{ $matches->links() }}
            </div>
        @endif
    </div>

    @push('modals')
        @include('partials.match-modal')
    @endpush

    <script>
        (() => {
            const rows = document.querySelectorAll('[data-match-id]');
            if (!rows.length) return;

            const renderScore = (match) => {
                const status = match.status;
                const home = match.home_score ?? 0;
                const away = match.away_score ?? 0;
                const minute = (status === 'LIVE' || status === 'IN_PLAY') && match.minute ? ' · ' + match.minute + "′" : '';
                const label = match.status_label || 'À VENIR';
                const live = match.is_live;
                const kind = live ? 'mc-score--live'
                    : (status === 'FINISHED' ? 'mc-score--finished'
                        : (status === 'POSTPONED' || status === 'CANCELLED' ? 'mc-score--muted' : 'mc-score--upcoming'));
                const score = (status === 'SCHEDULED' || status === 'TIMED') ? '' : ' ' + home + '–' + away;
                const safeLabel = String(label).replace(/[&<>"']/g, (character) => ({
                    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
                })[character]);
                return '<span class="mc-score ' + kind + '">' + safeLabel + score + minute + '</span>';
            };

            const refreshLiveScores = async () => {
                try {
                    const response = await fetch('{{ url('/api/matches/live') }}', {
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                    });
                    if (!response.ok) return;
                    const payload = await response.json();
                    (payload.data || []).forEach((match) => {
                        document.querySelectorAll('[data-match-id="' + match.id + '"] [data-live-score]')
                            .forEach((cell) => { cell.innerHTML = renderScore(match); });
                    });
                } catch (_) {
                    // L'affichage serveur reste disponible si le polling échoue.
                }
            };

            refreshLiveScores();
            window.setInterval(refreshLiveScores, 30000);
        })();
    </script>
</x-app-layout>
