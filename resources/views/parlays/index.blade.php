<x-app-layout>
    <!-- En-tête de la page Combinés -->
    <div class="consumer-page space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-line">
        <div>
            <div class="flex items-center gap-2">
                <h1 class="text-xl font-bold tracking-tight text-ink">Combinés Quotidiens</h1>
                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-bronze/20 text-bronze border border-bronze/40 mono">
                    PROBABILISTE
                </span>
            </div>
            <p class="text-xs text-ink-muted mt-1">
                Coupons 1N2 évalués avec les cotes réelles ; scénarios de buts, BTTS, clean sheet et marges issus de la matrice Dixon-Coles.
            </p>
        </div>

        <div class="flex items-center gap-2">
            <form id="regenerate-parlay-form" method="POST" action="{{ route('parlays.generate', ['date' => $date->toDateString()]) }}">
                @csrf
                <button type="submit" id="btn-regenerate" class="flex items-center gap-1.5 px-3 py-2 rounded-md bg-element border border-line hover:border-bronze text-xs font-semibold text-ink transition-colors mono cursor-pointer">
                    <svg id="regenerate-icon" class="w-3.5 h-3.5 text-bronze" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                    </svg>
                    <span id="regenerate-text">Régénérer</span>
                </button>
            </form>
        </div>
    </div>

    <!-- Feedback AJAX Dynamique -->
    <div id="ajax-feedback" class="hidden p-3 rounded bg-success/15 border border-success/30 text-xs text-success flex items-center justify-between">
        <span id="ajax-feedback-text"></span>
        <span id="ajax-feedback-time" class="mono text-[10px] text-ink-muted"></span>
    </div>

    <!-- Bannière de Transparence & Éthique (CDC Section 9 & 28) -->
    <div class="p-3.5 rounded bg-panel border border-line text-xs text-ink-muted flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <span class="w-2 h-2 rounded-full bg-success shrink-0"></span>
            <span>
                Les scénarios de marchés alternatifs utilisent les probabilités de la matrice de scores ; leurs cotes sont théoriques, sans EV bookmaker. Aucune issue n’est garantie.
            </span>
        </div>
        <div class="mono text-[11px] text-bronze">
            Date d'évaluation : {{ $date->translatedFormat('d F Y') }} (Africa/Douala)
        </div>
    </div>

    <!-- Grille des Combinés Générés -->
    <div id="parlays-container" class="space-y-6">
        @forelse($parlays as $parlay)
            @php
                $modelPriced = collect($parlay->selections_json)->every(
                    fn (array $selection) => ($selection['price_basis'] ?? 'bookmaker') === 'model_fair'
                );
                $limitedHistory = collect($parlay->selections_json)->contains(
                    fn (array $selection) => (bool) ($selection['limited_team_history'] ?? false)
                );
            @endphp
            <div class="p-5 rounded-lg bg-card border border-line hover:border-line-strong transition-colors space-y-4">
                <!-- En-tête de la carte Combiné -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-line/60">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-bold text-ink">{{ $parlay->title }}</span>
                            @if($parlay->risk_level === 'MODERE')
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-success/20 text-success border border-success/40 uppercase mono">
                                    Risque Modéré
                                </span>
                            @elseif($parlay->risk_level === 'EQUILIBRE')
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-bronze/20 text-bronze border border-bronze/40 uppercase mono">
                                    Équilibré
                                </span>
                            @else
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-danger/20 text-danger border border-danger/40 uppercase mono">
                                    Audacieux
                                </span>
                            @endif
                        </div>
                        <div class="text-[11px] text-ink-muted mt-0.5 mono">
                            Modèle : {{ $parlay->model_version }} · {{ $parlay->selections_count }} sélections · Généré le {{ $parlay->created_at->format('d/m à H:i') }}
                        </div>
                        @php
                            $latestOddsStamp = collect($parlay->selections_json ?? [])
                                ->pluck('odds_updated_at')
                                ->filter()
                                ->map(fn ($value) => \Carbon\Carbon::parse($value)->timezone('Africa/Douala'))
                                ->sortDesc()
                                ->first();
                        @endphp
                        <div class="text-[11px] mt-0.5 mono {{ $latestOddsStamp ? 'text-bronze' : 'text-ink-muted' }}">
                            @if($latestOddsStamp)
                                Cotes relevées à {{ $latestOddsStamp->format('H:i') }} (WAT)
                            @else
                                Cotes du modèle, sans relevé bookmaker horodaté
                            @endif
                        </div>
                    </div>

                    <!-- Métriques Globales du Combiné -->
                    <div class="flex items-center gap-3">
                        <div class="text-right">
                            <div class="text-[10px] text-ink-muted">{{ $modelPriced ? 'Cote juste indicative' : 'Cote totale marché' }}</div>
                            <div class="text-lg font-extrabold mono text-ink">{{ number_format($parlay->combined_odds, 2) }}</div>
                        </div>
                        <div class="text-right border-l border-line pl-3">
                            <div class="text-[10px] text-ink-muted">Produit indicatif</div>
                            <div class="text-lg font-extrabold mono text-success">{{ round($parlay->combined_prob * 100, 1) }}%</div>
                        </div>
                        <div class="text-right border-l border-line pl-3">
                            <div class="text-[10px] text-ink-muted">Indice Risque</div>
                            <div class="text-lg font-extrabold mono text-bronze">{{ $parlay->risk_score }}/10</div>
                        </div>
                    </div>
                </div>

                @if($modelPriced)
                    <p class="text-[11px] text-bronze">
                        Scénario calculé depuis les probabilités du modèle : cette cote n’est pas une cote proposée par un bookmaker et l’espérance de valeur n’est pas calculée.
                        @if($limitedHistory)
                            Seuils renforcés en raison d’un historique limité pour une ou plusieurs équipes.
                        @endif
                    </p>
                @endif

                <!-- Liste des Sélections Détaillées -->
                <div class="space-y-2">
                    <div class="text-xs font-semibold text-ink-muted uppercase tracking-wider mono">
                        Sélections incluses :
                    </div>
                    <div class="divide-y divide-line/40 border border-line/60 rounded-md overflow-hidden bg-canvas">
                        @foreach($parlay->selections_json as $sel)
                            <div class="p-3 flex flex-col md:flex-row md:items-center justify-between gap-3 text-xs hover:bg-card transition-colors">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2 text-[10px] text-ink-muted mono">
                                        <span>{{ $sel['league'] ?? 'Ligue' }}</span>
                                        <span>·</span>
                                        <span>{{ \Carbon\Carbon::parse($sel['match_date_utc'])->timezone('Africa/Douala')->translatedFormat('d M H:i') }} WAT</span>
                                    </div>
                                    <div class="font-bold text-ink text-sm mt-0.5">
                                        {{ $sel['match_label'] }}
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-4 text-right">
                                    <div>
                                        <div class="text-[10px] text-ink-muted">Sélection</div>
                                        <div class="font-bold text-bronze">{{ $sel['selection_label'] }}</div>
                                    </div>
                                    <div class="mono">
                                        <div class="text-[10px] text-ink-muted">Probabilité Modèle</div>
                                        <div class="font-semibold text-ink">{{ $sel['model_prob_pct'] }}%</div>
                                    </div>
                                    <div class="mono">
                                        <div class="text-[10px] text-ink-muted">{{ ($sel['price_basis'] ?? 'bookmaker') === 'model_fair' ? 'Cote juste modèle' : 'Cote Marché' }}</div>
                                        <div class="font-bold text-ink">{{ number_format($sel['odds'], 2) }}</div>
                                        @if(!empty($sel['odds_updated_at']))
                                            <div class="text-[10px] text-ink-muted">relevée {{ \Carbon\Carbon::parse($sel['odds_updated_at'])->timezone('Africa/Douala')->format('d/m H:i') }}</div>
                                        @endif
                                    </div>
                                    <div class="mono text-[10px] text-ink-muted hidden sm:block">
                                        <div>Source : <span class="text-ink">{{ $sel['odds_source'] ?? 'Pinnacle' }}</span></div>
                                        @if(($sel['ev_pct'] ?? null) !== null)
                                            <div>EV : <span class="{{ $sel['ev_pct'] >= 0 ? 'text-success' : 'text-ink-muted' }}">{{ $sel['ev_pct'] > 0 ? '+' : '' }}{{ $sel['ev_pct'] }}%</span></div>
                                        @else
                                            <div>EV : non calculée</div>
                                        @endif
                                    </div>
                                    <div>
                                        <button type="button" onclick="openMatchModal({{ $sel['match_id'] }})" class="p-1.5 rounded hover:bg-element text-ink-muted hover:text-bronze transition-colors cursor-pointer" title="Consulter l'analyse complète">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"></path></svg>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <!-- Analyse & Avertissement de Risque du Combiné -->
                @if(!empty($parlay->ai_analysis))
                    <div class="p-3.5 rounded bg-panel border border-line space-y-2">
                        <div class="flex items-center justify-between text-xs pb-1.5 border-b border-line/40">
                            <span class="font-semibold text-bronze flex items-center gap-1.5">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                                Analyse du Risque du Combiné
                            </span>
                        </div>
                        <div class="text-xs text-ink leading-relaxed whitespace-pre-line">
                            {{ $parlay->ai_analysis }}
                        </div>
                    </div>
                @endif
            </div>
        @empty
            <div class="p-12 text-center rounded-lg bg-card border border-line space-y-3">
                <div class="text-sm font-semibold text-ink">Aucun combiné disponible pour cette date</div>
                <p class="text-xs text-ink-muted max-w-md mx-auto">
                    Les combinés marché nécessitent des cotes réelles. Les scénarios de marchés alternatifs sont proposés uniquement si le modèle fournit des probabilités suffisamment fiables.
                </p>
                <button type="button" onclick="document.getElementById('regenerate-parlay-form').requestSubmit()" class="mt-2 px-4 py-2 rounded bg-bronze text-canvas font-bold text-xs hover:bg-bronze-deep transition-colors mono cursor-pointer">
                    Lancer l’évaluation des combinés
                </button>
            </div>
        @endforelse
    </div>

    <!-- Section Historique Récent -->
    @if($history->isNotEmpty())
        <div class="pt-6 border-t border-line space-y-3">
            <h2 class="text-sm font-bold text-ink">Historique des Combinés Récents</h2>
            <div class="divide-y divide-line border border-line rounded-md overflow-hidden bg-card">
                @foreach($history as $item)
                    <div class="p-3 flex items-center justify-between text-xs">
                        <div>
                            <span class="font-bold text-ink">{{ $item->title }}</span>
                            <span class="text-[10px] text-ink-muted ml-2 mono">{{ $item->date_for->translatedFormat('d M Y') }}</span>
                        </div>
                        <div class="flex items-center gap-4 mono">
                            <span>Cote : <strong class="text-ink">{{ number_format($item->combined_odds, 2) }}</strong></span>
                            <span>Proba : <strong class="text-success">{{ round($item->combined_prob * 100, 1) }}%</strong></span>
                            <span class="px-2 py-0.5 rounded text-[10px] {{ $item->status === 'WON' ? 'bg-success/20 text-success' : ($item->status === 'LOST' ? 'bg-danger/20 text-danger' : 'bg-element text-ink-muted') }}">
                                {{ $item->status }}
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Script AJAX pour le bouton Régénérer -->
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('regenerate-parlay-form');
            if (!form) return;

            const btn = document.getElementById('btn-regenerate');
            const icon = document.getElementById('regenerate-icon');
            const btnText = document.getElementById('regenerate-text');
            const feedback = document.getElementById('ajax-feedback');
            const feedbackText = document.getElementById('ajax-feedback-text');
            const feedbackTime = document.getElementById('ajax-feedback-time');

            form.addEventListener('submit', function (e) {
                e.preventDefault();

                // État de chargement
                btn.disabled = true;
                icon.classList.add('animate-spin');
                btnText.innerText = 'Calcul en cours...';

                fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        feedback.classList.remove('hidden');
                        feedbackText.innerText = '✅ ' + data.message;
                        feedbackTime.innerText = 'Actualisé à ' + data.generated_at;

                        // Rechargement fluide de la page pour actualiser les cartes avec les données fraîches
                        setTimeout(() => {
                            window.location.reload();
                        }, 600);
                    }
                })
                .catch(err => {
                    console.error('Erreur régénération combinés:', err);
                    // Repli sur soumission classique
                    form.submit();
                })
                .finally(() => {
                    btn.disabled = false;
                    icon.classList.remove('animate-spin');
                    btnText.innerText = 'Régénérer';
                });
            });
        });
    </script>
</x-app-layout>
