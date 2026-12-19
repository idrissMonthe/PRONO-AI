<x-app-layout>
    <div class="lab-page">
        <header class="lab-masthead">
            <div class="lab-masthead-copy">
                <p class="hm-kicker">Combinés quotidiens · Africa/Douala</p>
                <h1>Combinés <span class="lab-serif">probabilistes, évalués sur les cotes réelles.</span></h1>
                <p class="lab-deck">Coupons 1N2 évalués avec les cotes réelles ; scénarios de buts, BTTS, clean sheet et marges issus de la matrice Dixon-Coles.</p>
            </div>
            <aside class="lab-masthead-actions">
                <span class="lab-badge is-warn">Probabiliste</span>
                <span class="lab-kicker-meta">{{ $date->translatedFormat('d F Y') }} · Africa/Douala</span>
            </aside>
        </header>

        <!-- Feedback AJAX Dynamique -->
        <div id="ajax-feedback" class="hidden pl-feedback">
            <span id="ajax-feedback-text"></span>
            <span id="ajax-feedback-time" class="lab-kicker-meta"></span>
        </div>

        <div class="pl-actions">
            <form id="regenerate-parlay-form" method="POST" action="{{ route('parlays.generate', ['date' => $date->toDateString()]) }}">
                @csrf
                <button type="submit" id="btn-regenerate" class="lab-btn lab-btn-ghost">
                    <svg id="regenerate-icon" width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                    </svg>
                    <span id="regenerate-text">Régénérer</span>
                </button>
            </form>
        </div>

        <!-- Bannière de Transparence & Éthique -->
        <div class="pl-transparency">
            <span>
                Les scénarios de marchés alternatifs utilisent les probabilités de la matrice de scores ; leurs cotes sont théoriques, sans EV bookmaker. Aucune issue n’est garantie.
                Les matchs sans cote bookmaker récente (par exemple la Taça de Portugal) sont exclus des combinés à cote réelle ; leurs pronostics restent visibles ailleurs.
            </span>
            <span>Évaluation : {{ $date->translatedFormat('d F Y') }}</span>
        </div>

        <!-- Grille des Combinés Générés -->
        <div id="parlays-container" class="lab-page" style="gap:20px">
            @forelse($parlays as $parlay)
                @php
                    $modelPriced = collect($parlay->selections_json)->every(
                        fn (array $selection) => ($selection['price_basis'] ?? 'bookmaker') === 'model_fair'
                    );
                    $limitedHistory = collect($parlay->selections_json)->contains(
                        fn (array $selection) => (bool) ($selection['limited_history'] ?? $selection['limited_team_history'] ?? false)
                    );
                    $latestOddsStamp = collect($parlay->selections_json ?? [])
                        ->pluck('odds_updated_at')
                        ->filter()
                        ->map(fn ($value) => \Carbon\Carbon::parse($value)->timezone('Africa/Douala'))
                        ->sortDesc()
                        ->first();
                @endphp
                <article class="pl-card">
                    <div class="pl-card-head">
                        <div>
                            <div class="pl-card-title">
                                <strong>{{ $parlay->title }}</strong>
                                @if($parlay->risk_level === 'MODERE')
                                    <span class="lab-badge is-ok">Risque modéré</span>
                                @elseif($parlay->risk_level === 'EQUILIBRE')
                                    <span class="lab-badge is-warn">Équilibré</span>
                                @else
                                    <span class="lab-badge is-bad">Audacieux</span>
                                @endif
                            </div>
                            <div class="lab-kicker-meta" style="margin-top:5px">
                                Modèle : {{ $parlay->model_version }} · {{ $parlay->selections_count }} sélections · Généré le {{ $parlay->created_at->format('d/m à H:i') }}
                            </div>
                            <div class="lab-kicker-meta" style="margin-top:3px; {{ $latestOddsStamp ? 'color:var(--hm-ochre-ink)' : '' }}">
                                @if($latestOddsStamp)
                                    Cotes relevées à {{ $latestOddsStamp->format('H:i') }} (WAT)
                                @else
                                    Cotes du modèle, sans relevé bookmaker horodaté
                                @endif
                            </div>
                        </div>

                        <div class="pl-metrics">
                            <div class="pl-metric">
                                <span>{{ $modelPriced ? 'Cote juste indicative' : 'Cote totale marché' }}</span>
                                <strong>{{ number_format($parlay->combined_odds, 2) }}</strong>
                            </div>
                            <div class="pl-metric">
                                <span>Produit indicatif</span>
                                <strong class="lab-pos">{{ round($parlay->combined_prob * 100, 1) }}%</strong>
                            </div>
                            <div class="pl-metric">
                                <span>Indice risque</span>
                                <strong class="lab-ochre">{{ $parlay->risk_score }}/10</strong>
                            </div>
                        </div>
                    </div>

                    @if($modelPriced)
                        <p class="pl-model-note">
                            Scénario calculé depuis les probabilités du modèle : cette cote n’est pas une cote proposée par un bookmaker et l’espérance de valeur n’est pas calculée.
                            @if($limitedHistory)
                                Seuils renforcés en raison d’un historique limité pour une ou plusieurs équipes.
                            @endif
                        </p>
                    @endif

                    <ul class="pl-sels">
                        @foreach($parlay->selections_json as $sel)
                            <li class="pl-sel">
                                <div>
                                    <div class="pl-sel-meta">
                                        <span>{{ $sel['league'] ?? 'Ligue' }}</span>
                                        <span>·</span>
                                        <span>{{ \Carbon\Carbon::parse($sel['match_date_utc'])->timezone('Africa/Douala')->translatedFormat('d M H:i') }} WAT</span>
                                    </div>
                                    <strong class="pl-sel-match">{{ $sel['match_label'] }}</strong>
                                </div>

                                <div class="pl-sel-figures">
                                    <div>
                                        <span>Sélection</span>
                                        <strong class="lab-ochre">{{ $sel['selection_label'] }}</strong>
                                    </div>
                                    <div>
                                        <span>Probabilité modèle</span>
                                        <strong>{{ $sel['model_prob_pct'] }}%</strong>
                                    </div>
                                    <div>
                                        <span>{{ ($sel['price_basis'] ?? 'bookmaker') === 'model_fair' ? 'Cote juste modèle' : 'Cote marché' }}</span>
                                        <strong>{{ number_format($sel['odds'], 2) }}</strong>
                                        @if(!empty($sel['odds_updated_at']))
                                            <small>relevée {{ \Carbon\Carbon::parse($sel['odds_updated_at'])->timezone('Africa/Douala')->format('d/m H:i') }}</small>
                                        @endif
                                    </div>
                                    <div>
                                        <span>Source</span>
                                        <strong>{{ $sel['odds_source'] ?? 'Pinnacle' }}</strong>
                                        @if(($sel['ev_pct'] ?? null) !== null)
                                            <small>EV : <span class="{{ $sel['ev_pct'] >= 0 ? 'lab-pos' : '' }}">{{ $sel['ev_pct'] > 0 ? '+' : '' }}{{ $sel['ev_pct'] }}%</span></small>
                                        @else
                                            <small>EV : non calculée</small>
                                        @endif
                                    </div>
                                    @if(!empty($sel['match_id']))
                                        <button type="button" onclick="openMatchModal({{ $sel['match_id'] }})" class="pl-icon-btn" title="Consulter l’analyse complète" aria-label="Consulter l’analyse complète de {{ $sel['match_label'] }}">
                                            <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"></path></svg>
                                        </button>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    @if(!empty($parlay->ai_analysis))
                        <div class="pl-ai">
                            <strong>Analyse du risque du combiné</strong>
                            <p>{{ $parlay->ai_analysis }}</p>
                        </div>
                    @endif
                </article>
            @empty
                <div class="lab-empty">
                    <h3>Aucun combiné disponible pour cette date</h3>
                    <p>Les combinés marché nécessitent des cotes réelles. Les scénarios de marchés alternatifs sont proposés uniquement si le modèle fournit des probabilités suffisamment fiables.</p>
                    <button type="button" onclick="document.getElementById('regenerate-parlay-form').requestSubmit()" class="lab-btn" style="margin-top:16px">
                        Lancer l’évaluation des combinés
                    </button>
                </div>
            @endforelse
        </div>

        <!-- Section Historique Récent -->
        @if($history->isNotEmpty())
            <section class="lab-section" aria-labelledby="pl-history-title">
                <div class="lab-head">
                    <div class="lab-head-ing">
                        <p class="hm-kicker">Historique</p>
                        <h2 id="pl-history-title">Combinés récents</h2>
                    </div>
                </div>
                <div style="margin-top:6px">
                    @foreach($history as $item)
                        <div class="pl-history-row">
                            <div>
                                <strong>{{ $item->title }}</strong>
                                <time>{{ $item->date_for->translatedFormat('d M Y') }}</time>
                            </div>
                            <div class="pl-history-figures">
                                <span>Cote : <strong>{{ number_format($item->combined_odds, 2) }}</strong></span>
                                <span>Proba : <strong class="lab-pos">{{ round($item->combined_prob * 100, 1) }}%</strong></span>
                                <span class="lab-badge {{ $item->status === 'WON' ? 'is-ok' : ($item->status === 'LOST' ? 'is-bad' : '') }}">{{ $item->status }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <p class="lab-note">
            <strong>À retenir</strong>
            <span>Une probabilité n’est jamais une certitude. Les cotes théoriques et les scénarios ne garantissent aucun gain.</span>
        </p>
    </div>

    @push('modals')
        @include('partials.match-modal')
    @endpush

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
