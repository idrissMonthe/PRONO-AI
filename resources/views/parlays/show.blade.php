<x-app-layout>
    <div class="consumer-page space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-line">
            <div>
                <div class="flex items-center gap-2">
                    <h1 class="text-xl font-bold tracking-tight text-ink">{{ $parlay->title }}</h1>
                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-bronze/20 text-bronze border border-bronze/40 mono">
                        {{ $parlay->risk_level }}
                    </span>
                </div>
                <p class="text-xs text-ink-muted mt-1">
                    {{ $parlay->selections_count }} sélection(s) · modèle {{ $parlay->model_version }} ·
                    évalué pour le {{ \Carbon\Carbon::parse($parlay->date_for)->translatedFormat('d F Y') }} (Africa/Douala)
                </p>
                @php
                    $latestOddsStamp = collect($parlay->selections_json ?? [])
                        ->pluck('odds_updated_at')
                        ->filter()
                        ->map(fn ($value) => \Carbon\Carbon::parse($value)->timezone('Africa/Douala'))
                        ->sortDesc()
                        ->first();
                @endphp
                <p class="text-[11px] mt-0.5 mono {{ $latestOddsStamp ? 'text-bronze' : 'text-ink-muted' }}">
                    @if($latestOddsStamp)
                        Cotes relevées à {{ $latestOddsStamp->format('H:i') }} (WAT)
                    @else
                        Cotes du modèle, sans relevé bookmaker horodaté
                    @endif
                </p>
            </div>
            <a href="{{ route('parlays.index', ['date' => \Carbon\Carbon::parse($parlay->date_for)->toDateString()]) }}"
               class="px-3 py-2 rounded-md bg-element border border-line hover:border-bronze text-xs font-semibold text-ink mono">
                ← Retour aux combinés
            </a>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
            <div class="p-3 rounded bg-card border border-line">
                <div class="text-[10px] text-ink-muted">Cote totale</div>
                <div class="text-lg font-extrabold mono text-ink">{{ number_format($parlay->combined_odds, 2) }}</div>
            </div>
            <div class="p-3 rounded bg-card border border-line">
                <div class="text-[10px] text-ink-muted">Chances modèle</div>
                <div class="text-lg font-extrabold mono text-success">{{ round($parlay->combined_prob * 100, 1) }}%</div>
                <div class="text-[10px] text-ink-muted">Produit sous hypothèse d'indépendance</div>
            </div>
            <div class="p-3 rounded bg-card border border-line">
                <div class="text-[10px] text-ink-muted">Indice risque</div>
                <div class="text-lg font-extrabold mono text-bronze">{{ $parlay->risk_score }}/10</div>
            </div>
            <div class="p-3 rounded bg-card border border-line">
                <div class="text-[10px] text-ink-muted">Statut</div>
                <div class="text-lg font-extrabold mono text-ink">{{ $parlay->status }}</div>
            </div>
        </div>

        <div class="space-y-2">
            <div class="text-xs font-semibold text-ink-muted uppercase tracking-wider mono">Sélections incluses</div>
            <div class="divide-y divide-line/40 border border-line/60 rounded-md overflow-hidden bg-canvas">
                @foreach(($parlay->selections_json ?? []) as $sel)
                    <div class="p-3 flex flex-col md:flex-row md:items-center justify-between gap-3 text-xs">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 text-[10px] text-ink-muted mono">
                                <span>{{ $sel['league'] ?? 'Ligue' }}</span>
                                @if(!empty($sel['match_date_utc']))
                                    <span>·</span>
                                    <span>{{ \Carbon\Carbon::parse($sel['match_date_utc'])->timezone('Africa/Douala')->translatedFormat('d M H:i') }} WAT</span>
                                @endif
                            </div>
                            <div class="font-bold text-ink text-sm mt-0.5">{{ $sel['match_label'] ?? 'Rencontre' }}</div>
                        </div>
                        <div class="flex flex-wrap items-center gap-4">
                            <div>
                                <div class="text-[10px] text-ink-muted">Sélection</div>
                                <div class="font-bold text-bronze">{{ $sel['selection_label'] ?? '—' }}</div>
                            </div>
                            <div class="mono">
                                <div class="text-[10px] text-ink-muted">Probabilité modèle</div>
                                <div class="font-semibold text-ink">{{ $sel['model_prob_pct'] ?? '—' }}%</div>
                            </div>
                            <div class="mono">
                                <div class="text-[10px] text-ink-muted">{{ ($sel['price_basis'] ?? 'bookmaker') === 'model_fair' ? 'Cote juste modèle' : 'Cote marché' }}</div>
                                <div class="font-bold text-ink">{{ isset($sel['odds']) ? number_format($sel['odds'], 2) : '—' }}</div>
                                @if(!empty($sel['odds_updated_at']))
                                    <div class="text-[10px] text-ink-muted">relevée {{ \Carbon\Carbon::parse($sel['odds_updated_at'])->timezone('Africa/Douala')->format('d/m H:i') }}</div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        @if(!empty($parlay->ai_analysis))
            <div class="p-3.5 rounded bg-panel border border-line space-y-2">
                <div class="text-xs font-semibold text-bronze">Analyse du risque — {{ $parlay->ai_model_used }}</div>
                <div class="text-xs text-ink leading-relaxed whitespace-pre-line">{{ $parlay->ai_analysis }}</div>
            </div>
        @endif
    </div>
</x-app-layout>
