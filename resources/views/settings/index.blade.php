<x-app-layout>
    <div class="consumer-page space-y-6">
        <!-- En-tête -->
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-2 border-b border-line">
            <div>
                <h1 class="text-xl font-bold tracking-tight text-ink">Réglages</h1>
                <span class="sr-only">Centre de Diagnostic</span>
                <p class="text-xs text-ink-muted mt-1">État des services et préférences de l’analyse.</p>
            </div>
            <form method="POST" action="{{ route('settings.verify-ledger') }}">
                @csrf
                <button type="submit" class="bg-element border border-line hover:border-success text-xs font-semibold text-success py-2 px-4 rounded-md transition-colors mono">
                    Vérifier l’intégrité des analyses
                </button>
            </form>
        </div>

        <!-- 1. Centre de Diagnostic & Intégrité (CDC Section 10.1 & 15.10) -->
        <div class="lab-panel p-5 space-y-4">
                @if($oddsApiAlert)
                    <div class="rounded-lg border border-danger/50 bg-danger/10 px-4 py-3 text-xs text-ink">
                        <strong class="text-danger">The Odds API ne répond plus.</strong>
                        La dernière synchronisation a échoué. Les anciennes cotes sont conservées et aucune nouvelle cote n’est inventée.
                    </div>
                @endif
                <h2 class="text-sm font-semibold text-ink">
                État des services
            </h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <!-- Statut de la Chaîne -->
                @php
                    $integrityStatus = $integrity['status'] ?? 'not_run';
                @endphp
                <div class="p-4 rounded bg-element border border-line space-y-2">
                    <div class="text-ink-muted">Intégrité des analyses</div>
                    <div class="text-lg font-bold flex items-center gap-2 {{ $integrityStatus === 'valid' ? 'text-success' : ($integrityStatus === 'compromised' ? 'text-danger' : 'text-ink-muted') }}">
                        <span class="w-2.5 h-2.5 rounded-full {{ $integrityStatus === 'valid' ? 'bg-success' : ($integrityStatus === 'compromised' ? 'bg-danger' : 'bg-ink-muted') }}"></span>
                        {{ $integrityStatus === 'valid' ? 'Intégrité vérifiée' : ($integrityStatus === 'compromised' ? 'Intégrité compromise' : 'Non vérifiée') }}
                    </div>
                    <div class="text-[10px] text-ink-muted">
                        {{ $integrity['total_blocks'] }} analyse(s) contrôlée(s)
                        @if($integrityStatus === 'not_run')
                            · lancez la vérification avec le bouton ci-dessus
                        @endif
                    </div>
                    @if(!empty($integrity['checked_at']))
                        <div class="text-[10px] text-ink-muted">Dernière vérification : {{ \Carbon\Carbon::parse($integrity['checked_at'])->timezone('Africa/Douala')->format('d/m/Y \à H:i') }}</div>
                    @endif
                </div>

                <!-- FastAPI Service IA -->
                <div class="p-4 rounded bg-element border border-line space-y-2">
                    <div class="text-ink-muted">Calcul des analyses</div>
                    <div class="text-sm font-semibold flex items-center gap-2 {{ $aiServiceOnline ? 'text-success' : 'text-bronze' }}">
                        <span class="w-2.5 h-2.5 rounded-full {{ $aiServiceOnline ? 'bg-success' : 'bg-bronze' }}"></span>
                        {{ !$aiServiceOnline ? 'Indisponible' : ($aiModelLoaded ? 'Prêt' : 'En attente du modèle') }}
                    </div>
                    <div class="text-[10px] text-ink-muted">{{ $aiModelLoaded ? 'Analyses calculées normalement' : 'Les résultats sont indiqués comme non validés' }}</div>
                </div>
            </div>
        </div>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Détails des fournisseurs</summary>
            <div class="pt-4">
            <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                <span class="w-1.5 h-3 bg-bronze rounded-full"></span>
                État des Fournisseurs de Données & Cotes
            </h2>

            <div class="divide-y divide-line text-xs">
                @foreach($providers as $code => $prov)
                    <div class="py-3 flex items-center justify-between">
                        <div>
                            <span class="font-bold text-ink">{{ $prov['name'] }}</span>
                            <span class="text-[11px] text-ink-muted ml-2">({{ $code }})</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="px-2 py-0.5 rounded text-[10px] mono font-bold {{ $code === 'the_odds_api' && $oddsApiAlert ? 'bg-danger/20 text-danger' : ($prov['configured'] ? 'bg-success/20 text-success' : 'bg-element text-ink-muted') }}">
                                {{ $prov['status'] }}
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>
            </div>
        </details>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Options avancées</summary>
            <div class="pt-4">
            <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                <span class="w-1.5 h-3 bg-success rounded-full"></span>
                Seuils Statistiques & Préférences Métier
            </h2>

            <form method="POST" action="{{ route('settings.update') }}" class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                @csrf
                <div>
                    <label class="block text-ink-muted mb-1">Méthode de comparaison des cotes</label>
                    <select name="devig_method" class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                        <option value="shin" {{ ($settings['devig_method']['value'] ?? 'shin') === 'shin' ? 'selected' : '' }}>Shin</option>
                        <option value="power" {{ ($settings['devig_method']['value'] ?? '') === 'power' ? 'selected' : '' }}>Puissance</option>
                        <option value="proportional" {{ ($settings['devig_method']['value'] ?? '') === 'proportional' ? 'selected' : '' }}>Proportionnelle</option>
                    </select>
                </div>

                <div>
                    <label class="block text-ink-muted mb-1">Période de prise en compte des anciens matchs (jours)</label>
                    <input type="number" name="time_decay_half_life_days" value="{{ $settings['time_decay_half_life_days']['value'] ?? 365 }}" class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>

                <div>
                    <label class="block text-ink-muted mb-1">Seuil Qualité Minimale (Score 0 - 100)</label>
                    <input type="number" name="data_quality_min_score" value="{{ $settings['data_quality_min_score']['value'] ?? 60 }}" class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>

                <div>
                    <label class="block text-ink-muted mb-1">Écart minimal signalé (en %)</label>
                    <input type="number" step="0.1" name="min_edge_alert_pct" value="{{ $settings['min_edge_alert_pct']['value'] ?? 3.0 }}" class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>

                <div class="md:col-span-2 pt-2">
                    <label class="flex items-center gap-2 text-xs text-ink cursor-pointer">
                        <input type="checkbox" name="analysis_only_mode" value="1" {{ !empty($settings['analysis_only_mode']['value']) ? 'checked' : '' }} class="rounded border-line text-bronze">
                        <span>Masquer les cotes et simulations de pronostics</span>
                    </label>
                </div>

                <div class="md:col-span-2 pt-2">
                    <button type="submit" class="bg-bronze hover:bg-bronze-soft text-canvas font-bold py-2 px-6 rounded text-xs transition-colors">
                        Enregistrer les Paramètres
                    </button>
                </div>
            </form>
            </div>
        </details>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Historique des événements techniques</summary>
            <div class="pt-4">
            <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                <span class="w-1.5 h-3 bg-ink-muted rounded-full"></span>
                Journal d'Audit des Événements Techniques (audit_events)
            </h2>

            <div class="divide-y divide-line text-xs mono">
                @forelse($auditLogs as $log)
                    <div class="py-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-1">
                        <div class="flex items-center gap-2">
                            <span class="text-ink-muted">{{ $log->occurred_at_utc->format('d/m/Y H:i:s') }} UTC</span>
                            <span class="font-bold text-bronze">{{ $log->event_type }}</span>
                        </div>
                        <span class="text-ink-muted text-[11px] truncate max-w-full sm:max-w-md">{{ json_encode($log->details) }}</span>
                    </div>
                @empty
                    <div class="text-ink-muted py-2 text-center">Aucun événement d'audit récent.</div>
                @endforelse
            </div>
            </div>
        </details>

        <!-- Outils & Modules Techniques (Accès Arrière-Plan) -->
        <div class="p-4 rounded bg-panel border border-line flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 text-xs">
            <div>
                <span class="font-bold text-ink">Modules Techniques & Moteur Interne</span>
                <p class="text-[11px] text-ink-muted">Accès réservé pour l'administration des alias, l'ingestion brute et le registre des modèles.</p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('data.index') }}" class="px-3 py-1.5 rounded bg-element border border-line hover:border-bronze text-ink mono text-[11px] transition-colors">
                    Données & Alias
                </a>
            </div>
        </div>
    </div>
</x-app-layout>

