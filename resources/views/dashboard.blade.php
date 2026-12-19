<x-app-layout>
    <!-- En-tête Aujourd'hui (Dashboard) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-line">
        <div>
            <div class="flex items-center gap-2">
                <h1 class="text-xl font-bold tracking-tight text-ink">Aujourd’hui</h1>
                <span class="sr-only">Tableau de Bord Analytique</span>
                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-success/20 text-success border border-success/40 mono">
                    ASSISTANT PERSONNEL
                </span>
            </div>
            <p class="text-xs text-ink-muted mt-1">
                Rencontres clés, opportunités de valeur et combinés probabilistes du jour · Fuseau : <strong>Africa/Douala (WAT)</strong>
            </p>
        </div>
        <div class="flex items-center gap-3 text-xs">
            @if($lastSyncFormatted)
                <span class="px-2.5 py-1 rounded bg-panel border border-line text-ink-muted mono text-[11px] hidden md:inline-block">
                    Sync API : <strong class="text-ink">{{ $lastSyncFormatted }}</strong>
                </span>
            @endif
            <span class="px-2.5 py-1 rounded bg-panel border border-line text-ink-muted mono text-[11px]">
                Moteur : <strong class="text-success">{{ $championModel?->version_name ?? 'Dixon-Coles M3' }}</strong>
            </span>
            <a href="{{ route('settings.index') }}" class="p-1.5 rounded border border-line hover:border-bronze text-ink-muted hover:text-ink transition-colors" title="Paramètres & API">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
            </a>
        </div>
    </div>

    <!-- 1. KPIs Clés -->
    <div class="grid grid-cols-2 sm:grid-cols-4 divide-x divide-y sm:divide-y-0 divide-line border-y border-line py-2">
        <div class="px-3 py-2 first:pl-0">
            <div class="text-[11px] text-ink-muted">Rencontres au calendrier</div>
            <div class="text-xl font-bold mono text-ink">{{ $totalMatches }}</div>
        </div>
        <div class="px-3 py-2">
            <div class="text-[11px] text-ink-muted">Matchs programmés</div>
            <div class="text-xl font-bold mono text-ink">{{ $upcomingCount }}</div>
        </div>
        <div class="px-3 py-2">
            <div class="text-[11px] text-ink-muted">Analyses probabilistes</div>
            <div class="text-xl font-bold mono text-success">{{ $predictedMatches }}</div>
        </div>
        <div class="px-3 py-2 pr-0">
            <div class="text-[11px] text-ink-muted">Combinés du jour</div>
            <div class="text-xl font-bold mono text-bronze">{{ $dailyParlays->count() }}</div>
        </div>
    </div>

    <!-- 2. Section Combinés Proposés Automatiquement (Section 9 & 28) -->
    @if($dailyParlays->isNotEmpty())
        <div class="space-y-3">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-bronze"></span>
                    <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono">
                        Combinés Probabilistes du Jour (Génération Automatique)
                    </h2>
                </div>
                <a href="{{ route('parlays.index') }}" class="text-xs text-bronze hover:underline mono">
                    Consulter les combinés & détails →
                </a>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                @foreach($dailyParlays as $parlay)
                    <div class="p-4 rounded bg-card border border-line hover:border-bronze/50 transition-colors flex flex-col justify-between space-y-3">
                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase mono {{ $parlay->risk_level === 'MODERE' ? 'bg-success/20 text-success' : ($parlay->risk_level === 'EQUILIBRE' ? 'bg-bronze/20 text-bronze' : 'bg-danger/20 text-danger') }}">
                                    {{ $parlay->risk_level }}
                                </span>
                                <span class="text-xs font-bold mono text-ink">Cote : x{{ number_format($parlay->combined_odds, 2) }}</span>
                            </div>

                            <div class="font-bold text-sm text-ink leading-snug">
                                {{ $parlay->title }}
                            </div>

                            <div class="flex items-center justify-between py-1 px-2 rounded bg-canvas mono text-xs">
                                <div>
                                    <span class="text-[10px] text-ink-muted">Chances : </span>
                                    <strong class="text-success text-sm">{{ round($parlay->combined_prob * 100, 1) }}%</strong>
                                </div>
                                <div>
                                    <span class="text-[10px] text-ink-muted">Risque : </span>
                                    <strong class="text-bronze text-sm">{{ $parlay->risk_score }}/10</strong>
                                </div>
                            </div>

                            <ul class="space-y-1 text-xs">
                                @foreach(array_slice($parlay->selections_json, 0, 3) as $sel)
                                    <li class="flex items-center justify-between text-[11px] text-ink-muted">
                                        <span class="truncate max-w-[170px] text-ink">{{ $sel['selection_label'] }}</span>
                                        <span class="mono text-bronze">{{ number_format($sel['odds'], 2) }} ({{ $sel['model_prob_pct'] }}%)</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <a href="{{ route('parlays.index') }}" class="w-full text-center py-1.5 rounded bg-element hover:bg-line-soft border border-line text-xs font-semibold text-ink transition-colors mono">
                            Voir l'analyse complète
                        </a>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- 3. Section Opportunités de Valeur (Écarts Modèle vs Marché) -->
    <div class="space-y-3">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-success"></span>
                <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono">
                    Opportunités de Valeur Détectées (EV > 0)
                </h2>
            </div>
            <a href="{{ route('odds.index') }}" class="text-xs text-success hover:underline mono">
                Toutes les cotes & simulateur →
            </a>
        </div>

        @if(count($edges) > 0)
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach(array_slice($edges, 0, 3) as $edge)
                    <div onclick="openMatchModal({{ $edge['match']->id }})" class="p-3.5 rounded bg-panel border border-line hover:border-bronze transition-colors cursor-pointer space-y-2">
                        <div class="flex items-center justify-between text-xs gap-2">
                            <span class="font-bold text-ink truncate">{{ $edge['selection'] }}</span>
                            <span class="px-1.5 py-0.5 text-[10px] font-bold rounded uppercase shrink-0 {{ $edge['classification'] === 'robuste' ? 'bg-success/20 text-success border border-success/40' : 'bg-bronze/20 text-bronze border border-bronze/40' }}">
                                {{ $edge['classification'] }}
                            </span>
                        </div>
                        <div class="text-[11px] text-ink-muted flex flex-wrap items-center justify-between gap-1.5 mono">
                            <span>Cote marché : <strong class="text-ink">{{ $edge['market_odds'] }}</strong></span>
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
        @else
            <div class="p-4 rounded bg-card border border-line text-xs text-ink-muted text-center">
                Aucun écart de marché significatif actuellement selon les seuils de robustesse mathématique.
            </div>
        @endif
    </div>

    <!-- 4. Prochaines Rencontres & Analyse Probabiliste -->
    <div class="space-y-3">
        <div class="flex items-center justify-between">
            <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono">
                Prochaines Rencontres & Estimations
            </h2>
            <a href="{{ route('matches.index') }}" class="text-xs text-bronze hover:underline mono">
                Toutes les rencontres ({{ $upcomingCount }}) →
            </a>
        </div>

        <div class="divide-y divide-line border border-line rounded-md overflow-hidden bg-card">
            @forelse($upcomingMatches as $match)
                @php 
                    $pred = $match->officialPrediction;
                    $mDateWat = $match->match_date_utc->timezone('Africa/Douala');
                @endphp
                <div onclick="openMatchModal({{ $match->id }})" class="p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-panel transition-colors cursor-pointer group">
                    <div class="min-w-0">
                        <div class="text-[11px] text-ink-muted mono">
                            {{ $match->league->name ?? 'Ligue' }} · {{ $mDateWat->translatedFormat('d M, H:i') }} WAT
                        </div>
                        <div class="font-bold text-sm text-ink group-hover:text-bronze transition-colors mt-0.5">
                            {{ $match->homeTeam->name }} <span class="text-ink-muted font-normal text-xs">vs</span> {{ $match->awayTeam->name }}
                        </div>
                    </div>

                    <div class="flex items-center gap-3">
                        @if($pred)
                            <div class="flex items-center gap-1.5 text-xs mono">
                                <span class="px-2 py-1 rounded bg-canvas border border-line">
                                    1: <strong class="text-success">{{ round($pred->prob_home * 100) }}%</strong>
                                </span>
                                <span class="px-2 py-1 rounded bg-canvas border border-line">
                                    N: <strong class="text-ink-muted">{{ round($pred->prob_draw * 100) }}%</strong>
                                </span>
                                <span class="px-2 py-1 rounded bg-canvas border border-line">
                                    2: <strong class="text-danger">{{ round($pred->prob_away * 100) }}%</strong>
                                </span>
                            </div>
                        @else
                            <span class="text-xs text-ink-muted mono">Calcul disponible</span>
                        @endif

                        <button type="button" onclick="event.stopPropagation(); openMatchModal({{ $match->id }})" class="px-3 py-1 rounded bg-element hover:bg-line-soft border border-line text-xs font-semibold text-bronze transition-colors mono shrink-0 cursor-pointer">
                            Fiche & IA →
                        </button>
                    </div>
                </div>
            @empty
                <div class="p-8 text-center text-xs text-ink-muted">
                    Aucune rencontre programmée. Utilisez les fonctions de synchronisation dans Paramètres.
                </div>
            @endforelse
        </div>
    </div>

    <!-- 5. Résultats Récents -->
    @if($recentFinished->isNotEmpty())
        <div class="space-y-2 pt-2">
            <h2 class="text-xs font-bold text-ink-muted uppercase tracking-wider mono">
                Derniers Résultats Enregistrés
            </h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                @foreach($recentFinished as $fm)
                    <div onclick="openMatchModal({{ $fm->id }})" class="p-2.5 rounded bg-card border border-line hover:border-bronze transition-colors cursor-pointer flex items-center justify-between text-xs">
                        <span class="text-ink font-medium truncate">{{ $fm->homeTeam->short_name }} vs {{ $fm->awayTeam->short_name }}</span>
                        <span class="mono font-bold text-bronze px-2 py-0.5 rounded bg-element shrink-0">
                            {{ $fm->home_score }} - {{ $fm->away_score }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Inclusion du Modal d'Analyse (4 Onglets) -->
    @push('modals')
        @include('partials.match-modal')
    @endpush
</x-app-layout>
