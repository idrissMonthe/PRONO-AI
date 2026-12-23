<x-app-layout>
    <div class="st-page">
        <header class="st-masthead">
            <div class="st-masthead-copy">
                <p class="hm-kicker">Réglages · Centre de diagnostic</p>
                <h1>Réglages <span class="st-serif">état des services et préférences.</span></h1>
                <p class="st-deck">Vérifiez l’intégrité des analyses, l’état des fournisseurs de données et les seuils du modèle.</p>
            </div>
            <div class="st-masthead-actions">
                <form method="POST" action="{{ route('settings.verify-ledger') }}">
                    @csrf
                    <button type="submit" class="st-verify-btn">Vérifier l’intégrité des analyses</button>
                </form>
            </div>
        </header>

        @if($oddsApiAlert)
            <div class="st-alert is-danger" role="status">
                <strong>The Odds API ne répond plus.</strong>
                La dernière synchronisation a échoué. Les anciennes cotes sont conservées et aucune nouvelle cote n’est inventée.
            </div>
        @endif
        @if(!empty($apiFootballPause))
            <div class="st-alert" role="status">
                <strong>API-Football est en pause.</strong>
                Le plan actuel ne donne accès à aucune compétition (catalogue vide). Les appels sont arrêtés jusqu’au {{ \Carbon\Carbon::parse($apiFootballPause['until'])->timezone('Africa/Douala')->format('d/m/Y à H:i') }} (Africa/Douala) pour économiser le quota. Les autres sources continuent d’alimenter les matchs.
            </div>
        @endif

        <section class="st-section" aria-labelledby="services-title">
            <p class="hm-kicker">Diagnostic</p>
            <h2 id="services-title">État des services</h2>

            <div class="st-status-grid">
                @php
                    $integrityStatus = $integrity['status'] ?? 'not_run';
                @endphp
                <article class="st-status-card">
                    <span class="st-status-label">Intégrité des analyses</span>
                    <strong class="st-status-value {{ $integrityStatus === 'valid' ? 'is-ok' : ($integrityStatus === 'compromised' ? 'is-bad' : 'is-idle') }}">
                        <span class="st-dot" aria-hidden="true"></span>
                        {{ $integrityStatus === 'valid' ? 'Intégrité vérifiée' : ($integrityStatus === 'compromised' ? 'Intégrité compromise' : 'Non vérifiée') }}
                    </strong>
                    <p class="st-status-meta">
                        {{ $integrity['total_blocks'] }} analyse(s) contrôlée(s)
                        @if($integrityStatus === 'not_run')
                            · lancez la vérification avec le bouton ci-dessus
                        @endif
                    </p>
                    @if(!empty($integrity['checked_at']))
                        <p class="st-status-meta">Dernière vérification : {{ \Carbon\Carbon::parse($integrity['checked_at'])->timezone('Africa/Douala')->format('d/m/Y \à H:i') }}</p>
                    @endif
                </article>

                <article class="st-status-card">
                    <span class="st-status-label">Calcul des analyses</span>
                    <strong class="st-status-value {{ $aiServiceOnline ? 'is-ok' : 'is-warn' }}">
                        <span class="st-dot" aria-hidden="true"></span>
                        {{ !$aiServiceOnline ? 'Indisponible' : ($aiModelLoaded ? 'Prêt' : 'En attente du modèle') }}
                    </strong>
                    <p class="st-status-meta">{{ $aiModelLoaded ? 'Analyses calculées normalement' : 'Les résultats sont indiqués comme non validés' }}</p>
                </article>
            </div>
        </section>

        <section class="st-section st-providers">
            <details open>
                <summary>
                    <span><span class="hm-kicker">Sources</span> Détails des fournisseurs</span>
                </summary>
                <div class="st-provider-list">
                    @foreach($providers as $code => $prov)
                        <div class="st-provider-row">
                            <div>
                                <strong>{{ $prov['name'] }}</strong>
                                <small>({{ $code }})</small>
                            </div>
                            <span class="st-badge {{ $code === 'the_odds_api' && $oddsApiAlert ? 'is-bad' : (($code === 'api_football' && !empty($prov['paused'])) ? 'is-warn' : ($prov['configured'] ? 'is-ok' : '')) }}">
                                {{ $prov['status'] }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </details>
        </section>

        <section class="st-section st-providers" aria-labelledby="score-sources-title">
            <details open>
                <summary>
                    <span><span class="hm-kicker">Scores</span> <span id="score-sources-title">Source des derniers scores par compétition</span></span>
                </summary>
                <div class="st-provider-list">
                    @forelse($scoreSources as $source)
                        <div class="st-provider-row">
                            <div>
                                <strong>{{ $source['name'] }}</strong>
                                <small>({{ $source['code'] }})</small>
                                <div class="st-status-meta">
                                    @if($source['last_source'])
                                        Dernier score : {{ $source['last_source'] }}@if($source['last_count'] > 1) ({{ $source['last_count'] }} matchs)@endif
                                        @if($source['last_at']) · {{ $source['last_at']->timezone('Africa/Douala')->format('d/m/Y H:i') }}@endif
                                    @elseif($source['has_finished_matches'])
                                        Dernier score : source inconnue
                                    @else
                                        Dernier score : aucun depuis la mise en place
                                    @endif
                                    · Source principale : {{ $source['primary_label'] }}
                                </div>
                            </div>
                            <span class="st-badge {{ $source['fallback_active'] ? 'is-warn' : ($source['espn_configured'] ? 'is-ok' : '') }}">
                                Repli ESPN : {{ $source['fallback_label'] }}
                            </span>
                        </div>
                    @empty
                        <p class="st-audit-empty">Aucune compétition suivie pour les scores.</p>
                    @endforelse
                </div>
            </details>
        </section>

        <section class="st-section">
            <details>
                <summary>
                    <span><span class="hm-kicker">Options</span> Options avancées</span>
                </summary>
                <h3>Seuils statistiques &amp; préférences métier</h3>
                <form method="POST" action="{{ route('settings.update') }}" class="st-form">
                    @csrf
                    <div class="st-field">
                        <label for="devig_method">Méthode de comparaison des cotes</label>
                        <select id="devig_method" name="devig_method">
                            <option value="shin" {{ ($settings['devig_method']['value'] ?? 'shin') === 'shin' ? 'selected' : '' }}>Shin</option>
                            <option value="power" {{ ($settings['devig_method']['value'] ?? '') === 'power' ? 'selected' : '' }}>Puissance</option>
                            <option value="proportional" {{ ($settings['devig_method']['value'] ?? '') === 'proportional' ? 'selected' : '' }}>Proportionnelle</option>
                        </select>
                    </div>

                    <div class="st-field">
                        <label for="time_decay_half_life_days">Période de prise en compte des anciens matchs (jours)</label>
                        <input id="time_decay_half_life_days" type="number" name="time_decay_half_life_days" value="{{ $settings['time_decay_half_life_days']['value'] ?? 365 }}">
                    </div>

                    <div class="st-field">
                        <label for="data_quality_min_score">Seuil qualité minimale (score 0 - 100)</label>
                        <input id="data_quality_min_score" type="number" name="data_quality_min_score" value="{{ $settings['data_quality_min_score']['value'] ?? 60 }}">
                    </div>

                    <div class="st-field">
                        <label for="min_edge_alert_pct">Écart minimal signalé (en %)</label>
                        <input id="min_edge_alert_pct" type="number" step="0.1" name="min_edge_alert_pct" value="{{ $settings['min_edge_alert_pct']['value'] ?? 3.0 }}">
                    </div>

                    <label class="st-check">
                        <input type="checkbox" name="analysis_only_mode" value="1" {{ !empty($settings['analysis_only_mode']['value']) ? 'checked' : '' }}>
                        <span>Masquer les cotes et simulations de pronostics</span>
                    </label>

                    <div class="st-form-actions">
                        <button type="submit" class="st-save-btn">Enregistrer les paramètres</button>
                    </div>
                </form>
            </details>
        </section>

        <section class="st-section">
            <details>
                <summary>
                    <span><span class="hm-kicker">Journal</span> Historique des événements techniques</span>
                </summary>
                <div class="st-audit-list">
                    @forelse($auditLogs as $log)
                        <div class="st-audit-row">
                            <div>
                                <span class="st-audit-date">{{ $log->occurred_at_utc->format('d/m/Y H:i:s') }} UTC</span>
                                <strong class="st-audit-type">{{ $log->event_type }}</strong>
                            </div>
                            <code>{{ json_encode($log->details) }}</code>
                        </div>
                    @empty
                        <p class="st-audit-empty">Aucun événement d’audit récent.</p>
                    @endforelse
                </div>
            </details>
        </section>

        <div class="st-tech">
            <div>
                <strong>Modules techniques &amp; moteur interne</strong>
                <p>Accès réservé pour l’administration des alias, l’ingestion brute et le registre des modèles.</p>
            </div>
            <a href="{{ route('data.index') }}" class="st-tech-link">Données &amp; alias</a>
        </div>

        <p class="st-responsible">
            <strong>À retenir</strong>
            <span>Un outil d’analyse, pas une garantie de gain. Aucune mise réelle n’est effectuée.</span>
        </p>
    </div>
</x-app-layout>
