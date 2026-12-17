<x-app-layout>
    <div class="consumer-page space-y-5">
        <!-- En-tête -->
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-2 border-b border-line">
            <div>
                <h1 class="text-xl font-bold tracking-tight text-ink">Matchs & Calendrier</h1>
                <p class="text-xs text-ink-muted mt-1">
                    Rencontres réelles synchronisées depuis football-data.org · Fuseau : <strong>Africa/Douala (WAT / UTC+1)</strong>
                </p>
            </div>
            <div class="flex items-center gap-3">
                @if($lastSyncFormatted)
                    <div class="mono text-[11px] text-ink-muted">
                        Dernière sync API : <strong class="text-ink">{{ $lastSyncFormatted }}</strong>
                    </div>
                @endif
                <div class="mono text-xs text-ink-muted">
                    Affichés : <strong class="text-bronze">{{ $matches->total() }}</strong> match(s)
                </div>
            </div>
        </div>

        <!-- Onglets Temporels par Date (Africa/Douala) -->
        <div class="flex items-center gap-2 overflow-x-auto pb-1 text-xs mono">
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'today'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'today' ? 'bg-bronze text-canvas font-bold border-bronze' : 'bg-card text-ink-muted border-line hover:border-bronze hover:text-ink' }}">
                <span>Aujourd'hui</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ $dateFilter === 'today' ? 'bg-canvas/20 text-canvas' : 'bg-element text-bronze' }}">
                    {{ $counts['today'] }}
                </span>
            </a>

            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'tomorrow'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'tomorrow' ? 'bg-bronze text-canvas font-bold border-bronze' : 'bg-card text-ink-muted border-line hover:border-bronze hover:text-ink' }}">
                <span>Demain</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ $dateFilter === 'tomorrow' ? 'bg-canvas/20 text-canvas' : 'bg-element text-ink-muted' }}">
                    {{ $counts['tomorrow'] }}
                </span>
            </a>

            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'upcoming'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'upcoming' ? 'bg-bronze text-canvas font-bold border-bronze' : 'bg-card text-ink-muted border-line hover:border-bronze hover:text-ink' }}">
                <span>À venir</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ $dateFilter === 'upcoming' ? 'bg-canvas/20 text-canvas' : 'bg-element text-ink-muted' }}">
                    {{ $counts['upcoming'] }}
                </span>
            </a>

            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'live'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'live' ? 'bg-success text-canvas font-bold border-success' : 'bg-card text-ink-muted border-line hover:border-success hover:text-success' }}">
                <span class="w-2 h-2 rounded-full bg-success animate-pulse"></span>
                <span>En direct</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ $dateFilter === 'live' ? 'bg-canvas/20 text-canvas' : 'bg-element text-success' }}">
                    {{ $counts['live'] }}
                </span>
            </a>

            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'finished'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'finished' ? 'bg-bronze text-canvas font-bold border-bronze' : 'bg-card text-ink-muted border-line hover:border-bronze hover:text-ink' }}">
                <span>Terminés</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ $dateFilter === 'finished' ? 'bg-canvas/20 text-canvas' : 'bg-element text-ink-muted' }}">
                    {{ $counts['finished'] }}
                </span>
            </a>

            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['date_filter' => 'all'])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ $dateFilter === 'all' ? 'bg-bronze text-canvas font-bold border-bronze' : 'bg-card text-ink-muted border-line hover:border-bronze hover:text-ink' }}">
                <span>Tous</span>
            </a>
            <a href="{{ route('matches.index', array_merge(request()->except('page'), ['reliable' => 1])) }}"
               class="px-3 py-2 rounded-md border flex items-center gap-2 transition-colors {{ request()->boolean('reliable') ? 'bg-success text-canvas font-bold border-success' : 'bg-card text-ink-muted border-line hover:border-success hover:text-success' }}">
                <span>Fiables uniquement</span>
                <span class="px-1.5 py-0.2 rounded-full text-[10px] {{ request()->boolean('reliable') ? 'bg-canvas/20 text-canvas' : 'bg-element text-ink-muted' }}">
                    {{ $reliableCount }}
                </span>
            </a>
        </div>

        <!-- Barre de Filtres Complémentaires -->
        <form method="GET" action="{{ route('matches.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end pb-4 border-b border-line">
            <input type="hidden" name="date_filter" value="{{ $dateFilter }}">

            <div>
                <label class="block text-xs font-semibold text-ink-muted uppercase tracking-wider mb-1.5">Championnat</label>
                <select name="league_id" class="w-full bg-element border border-line rounded-md px-3 py-2 text-xs text-ink focus:border-bronze focus:outline-none">
                    <option value="">Tous les championnats</option>
                    @foreach($leagues as $league)
                        <option value="{{ $league->id }}" {{ request('league_id') == $league->id ? 'selected' : '' }}>
                            {{ $league->name }} ({{ $league->country }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-xs font-semibold text-ink-muted uppercase tracking-wider mb-1.5">Recherche Équipe</label>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="Ex: Arsenal, Real Madrid, PSG..." class="w-full bg-element border border-line rounded-md px-3 py-2 text-xs text-ink placeholder-ink-muted/50 focus:border-bronze focus:outline-none">
            </div>

            <div>
                <label class="block text-xs font-semibold text-ink-muted uppercase tracking-wider mb-1.5">Tri chronologique</label>
                <select name="sort" class="w-full bg-element border border-line rounded-md px-3 py-2 text-xs text-ink focus:border-bronze focus:outline-none">
                    <option value="date_asc" {{ request('sort', 'date_asc') === 'date_asc' ? 'selected' : '' }}>Chronologique (croissant)</option>
                    <option value="date_desc" {{ request('sort') === 'date_desc' ? 'selected' : '' }}>Antéchronologique (décroissant)</option>
                </select>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="flex-1 bg-bronze hover:bg-bronze-soft text-canvas font-bold py-2 px-4 rounded-md text-xs transition-colors cursor-pointer">
                    Filtrer
                </button>
                <a href="{{ route('matches.index', ['date_filter' => $dateFilter]) }}" class="px-3 py-2 rounded-md bg-element border border-line text-xs text-ink-muted hover:text-ink transition-colors">
                    Réinitialiser
                </a>
            </div>
        </form>

        <!-- Liste des Matchs -->
        <div class="lab-panel overflow-hidden">
            <!-- Mobile View (Cartes cliquables) -->
            <div class="md:hidden divide-y divide-line">
                @forelse($matches as $m)
                    @php 
                        $p = $m->officialPrediction; 
                        $mDateWat = $m->match_date_utc->timezone('Africa/Douala');
                        $pick = $publishedPicks[$m->id] ?? null;
                    @endphp
                    <article data-match-id="{{ $m->id }}" onclick="openMatchModal({{ $m->id }})" class="p-4 space-y-2 hover:bg-panel cursor-pointer transition-colors">
                        <div class="flex items-center justify-between gap-3 text-[11px] text-ink-muted">
                            <span>{{ $mDateWat->translatedFormat('d M · H:i') }} WAT</span>
                            <span class="text-bronze">{{ $m->league->name }}</span>
                        </div>
                        <div class="font-bold text-sm text-ink leading-snug">
                            {{ $m->homeTeam->name }} <span class="text-ink-muted font-normal text-xs">vs</span> {{ $m->awayTeam->name }}
                        </div>
                        <div class="flex items-center justify-between gap-3 text-xs">
                            <span data-live-score class="text-ink-muted">
                                @if($m->status === 'FINISHED')
                                    <strong class="text-bronze">{{ $m->home_score }} - {{ $m->away_score }}</strong>
                                @elseif(in_array($m->status, ['LIVE', 'IN_PLAY', 'PAUSED'], true))
                                    <span class="text-success font-bold animate-pulse">DIRECT {{ $m->home_score ?? 0 }}-{{ $m->away_score ?? 0 }}</span>
                                @else
                                    <span class="text-[10px] px-1.5 py-0.5 rounded bg-element text-ink-muted mono">À VENIR</span>
                                @endif
                            </span>
                            @if($p)
                                <span class="mono text-ink text-xs" aria-label="Chances 1N2">
                                    <span class="text-success">{{ round($p->prob_home * 100) }}%</span> · 
                                    <span class="text-ink-muted">{{ round($p->prob_draw * 100) }}%</span> · 
                                    <span class="text-danger">{{ round($p->prob_away * 100) }}%</span>
                                </span>
                            @else
                                <span class="text-ink-muted text-[11px]">Analyse disponible</span>
                            @endif
                        </div>
                        @if($pick)
                            <div onclick="event.stopPropagation()">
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
                            </div>
                        @endif
                    </article>
                @empty
                    <div class="p-8 text-center text-xs text-ink-muted space-y-2">
                        <div>Aucune rencontre ne correspond au filtre sélectionné pour cette date.</div>
                        <div class="text-[11px] text-ink-muted/70">Les rencontres sont synchronisées quotidiennement depuis l'API football-data.org.</div>
                    </div>
                @endforelse
            </div>

            <!-- Desktop View (Tableau cliquable) -->
            <div class="hidden md:block overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-xs">
                    <thead class="bg-card text-ink-muted border-b border-line uppercase tracking-wider mono text-[11px]">
                        <tr>
                            <th class="py-3 px-4">Date / Heure (WAT)</th>
                            <th class="py-3 px-4">Rencontre</th>
                            <th class="py-3 px-4 text-center">Statut / Score</th>
                            <th class="py-3 px-4 text-center">Probabilités 1N2</th>
                            <th class="py-3 px-4 text-center">Score Probable</th>
                            <th class="py-3 px-4 text-center">Qualité Données</th>
                            <th class="py-3 px-4 text-right">Analyse Détaillée</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse($matches as $m)
                            @php 
                                $p = $m->officialPrediction;
                                $mDateWat = $m->match_date_utc->timezone('Africa/Douala');
                                $pick = $publishedPicks[$m->id] ?? null;
                            @endphp
                            <tr data-match-id="{{ $m->id }}" onclick="openMatchModal({{ $m->id }})" class="hover:bg-panel/90 transition-colors cursor-pointer group">
                                <td class="py-3.5 px-4 text-ink-muted mono">
                                    <div class="font-bold text-ink">{{ $mDateWat->translatedFormat('d M Y') }}</div>
                                    <div class="text-[10px]">{{ $mDateWat->format('H:i') }} WAT · {{ $m->league->name }}</div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="font-bold text-sm text-ink flex items-center gap-2 group-hover:text-bronze transition-colors">
                                        <span>{{ $m->homeTeam->name }}</span>
                                        <span class="text-ink-muted font-normal text-xs">vs</span>
                                        <span>{{ $m->awayTeam->name }}</span>
                                    </div>
                                    @if($p)
                                        <div class="text-[10px] text-ink-muted mono mt-0.5">
                                            Buts attendus : <span class="text-success">{{ $p->home_lambda }}</span> - <span class="text-danger">{{ $p->away_lambda }}</span>
                                        </div>
                                        <div class="text-[10px] mt-1">
                                            @php($originLabel = $p->is_abstained ? 'Données limitées' : ($p->prediction_origin === 'AI_ESTIMATE' ? 'Analyse IA' : ($p->prediction_origin === 'AI_ASSISTED_PYTHON' ? 'Hybride' : 'Statistiques Python')))
                                            <span class="text-ink-muted">{{ $originLabel }}</span>
                                        </div>
                                    @elseif($m->analysis_status)
                                        <div class="text-[10px] text-bronze mt-1">{{ str_replace('_', ' ', $m->analysis_status) }}</div>
                                    @endif
                                </td>
                                <td data-live-score class="py-3.5 px-4 text-center">
                                    @if($m->status === 'FINISHED')
                                        <span class="mono font-extrabold text-sm px-2 py-0.5 rounded bg-element text-bronze">
                                            {{ $m->home_score }} - {{ $m->away_score }}
                                        </span>
                                    @elseif(in_array($m->status, ['LIVE', 'IN_PLAY', 'PAUSED'], true))
                                        <span class="text-[10px] px-2 py-0.5 rounded bg-success/20 text-success border border-success/40 mono font-bold animate-pulse">
                                            DIRECT {{ $m->home_score ?? 0 }}-{{ $m->away_score ?? 0 }}
                                        </span>
                                    @else
                                        <span class="text-[10px] px-2 py-0.5 rounded bg-element text-ink-muted border border-line mono">
                                            {{ $mDateWat->format('H:i') }}
                                        </span>
                                    @endif
                                </td>
                                <td class="py-3.5 px-4 text-center">
                                    @if($p)
                                        <div class="flex items-center justify-center gap-1.5 mono font-semibold">
                                            <span class="text-success" title="Victoire Domicile">{{ round($p->prob_home * 100) }}%</span>
                                            <span class="text-ink-muted" title="Nul">{{ round($p->prob_draw * 100) }}%</span>
                                            <span class="text-danger" title="Victoire Extérieur">{{ round($p->prob_away * 100) }}%</span>
                                        </div>
                                        @if(!empty($p->intervals_json['ci80']['home']))
                                            <div class="text-[9px] text-ink-muted/70 mono">
                                                CI80: {{ round($p->intervals_json['ci80']['home'][0] * 100) }}%–{{ round($p->intervals_json['ci80']['home'][1] * 100) }}%
                                            </div>
                                        @endif
                                    @else
                                        <span class="text-ink-muted italic">Calcul automatique</span>
                                    @endif
                                </td>
                                <td class="py-3.5 px-4 text-center mono">
                                    @if($p && !empty($p->top_scores_json))
                                        <span class="px-2 py-0.5 rounded bg-element text-ink font-bold">
                                            {{ $p->top_scores_json[0]['score'] }}
                                        </span>
                                        <div class="text-[9px] text-ink-muted">({{ round($p->top_scores_json[0]['p'] * 100) }}%)</div>
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                                <td class="py-3.5 px-4 text-center mono">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-bold {{ $m->quality_score >= 80 ? 'bg-success/15 text-success' : 'bg-bronze/15 text-bronze' }}">
                                        {{ round($m->quality_score) }}/100
                                    </span>
                                </td>
                                <td class="py-3.5 px-4 text-right">
                                    <div class="inline-flex flex-col items-end gap-1.5">
                                        <button type="button" onclick="event.stopPropagation(); openMatchModal({{ $m->id }})" class="inline-flex items-center gap-1 px-3 py-1.5 rounded bg-element border border-line text-xs font-medium text-bronze hover:border-bronze transition-colors cursor-pointer">
                                            Analyse →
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
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="py-12 text-center text-ink-muted space-y-2">
                                    <div class="text-sm font-semibold text-ink">
                                        {{ request()->boolean('reliable') ? 'Aucune prédiction finale validée actuellement' : 'Aucune rencontre disponible pour ce filtre' }}
                                    </div>
                                    <p class="text-xs text-ink-muted/70 max-w-md mx-auto">
                                        {{ request()->boolean('reliable')
                                            ? 'Le modèle s’abstient lorsqu’il ne dispose pas d’un signal suffisamment solide. Aucun choix n’est ajouté artificiellement.'
                                            : 'Oracle Foot affiche exclusivement les données officielles des compétitions configurées sans inventer de calendrier fictif.' }}
                                    </p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            @if($matches->hasPages())
                <div class="p-4 border-t border-line">
                    {{ $matches->links() }}
                </div>
            @endif
        </div>
    </div>

    <!-- Inclusion du Modal d'Analyse (4 Onglets) -->
    @include('partials.match-modal')

    <script>
        (() => {
            const rows = document.querySelectorAll('[data-match-id]');
            if (!rows.length) return;

            const renderScore = (match) => {
                const status = match.status;
                const home = match.home_score ?? 0;
                const away = match.away_score ?? 0;
                const minute = (status === 'LIVE' || status === 'IN_PLAY') && match.minute ? ' · ' + match.minute + "'" : '';
                const label = match.status_label || 'À VENIR';
                const live = match.is_live;
                const classes = live
                    ? 'text-[10px] px-2 py-0.5 rounded bg-success/20 text-success border border-success/40 mono font-bold animate-pulse whitespace-nowrap'
                    : status === 'FINISHED'
                        ? 'mono font-extrabold text-sm px-2 py-0.5 rounded bg-element text-bronze'
                        : 'text-[10px] px-2 py-0.5 rounded bg-element text-ink-muted border border-line mono';
                const score = (status === 'SCHEDULED' || status === 'TIMED') ? '' : ' ' + home + '-' + away;
                const safeLabel = String(label).replace(/[&<>"']/g, (character) => ({
                    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
                })[character]);
                return '<span class="' + classes + '">' + safeLabel + score + minute + '</span>';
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
