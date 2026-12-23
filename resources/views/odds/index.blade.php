<x-app-layout>
    <div class="consumer-page space-y-6">
        <!-- En-tête -->
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-2 border-b border-line">
            <div>
                <h1 class="text-xl font-bold tracking-tight text-ink">Cotes</h1>
                <p class="text-xs text-ink-muted mt-1">Comparez les cotes d’un match à l’analyse disponible.</p>
            </div>
        </div>

        <details class="border-b border-line pb-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Indicateurs de suivi avancés</summary>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 pt-3">
            <div class="lab-panel p-4">
                <div class="text-ink-muted text-xs mono mb-1">Total Pronostics Virtuels</div>
                <div class="text-2xl font-extrabold mono text-ink">{{ $totalBets }}</div>
                <div class="text-[10px] text-ink-muted mt-1">Simulations enregistrées</div>
            </div>

            <div class="lab-panel p-4">
                <div class="text-ink-muted text-xs mono mb-1">Résultat des simulations</div>
                <div class="text-2xl font-extrabold mono {{ $yield !== null && $yield >= 0 ? 'text-success' : 'text-ink-muted' }}">
                    {{ $yield !== null ? ($yield > 0 ? "+{$yield}" : $yield) . '%' : '—' }}
                </div>
                <div class="text-[10px] text-ink-muted mt-1">Sur base de mise fixe 1 unité</div>
            </div>

            <div class="lab-panel p-4">
                <div class="text-ink-muted text-xs mono mb-1">Cote Moyenne Prise</div>
                <div class="text-2xl font-extrabold mono text-bronze">{{ $avgOdds !== null ? $avgOdds : '—' }}</div>
                <div class="text-[10px] text-ink-muted mt-1">Source réelle The Odds API</div>
            </div>

            <div class="lab-panel p-4">
                <div class="text-ink-muted text-xs mono mb-1">Écart à la cote finale</div>
                <div class="text-2xl font-extrabold mono text-success">{{ $avgClv !== null ? number_format($avgClv * 100, 1) . '%' : '—' }}</div>
                <div class="text-[10px] text-ink-muted mt-1">CLV face à la clôture sans marge</div>
            </div>
            </div>
        </details>

        <!-- 2. Simulateur de Retrait de Marge (Devigging) Interactif (CDC 25.3) -->
        <div class="lab-panel p-5 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                        <span class="w-1.5 h-3 bg-bronze rounded-full"></span>
                        Comparer trois cotes
                    </h2>
                    <p class="text-[11px] text-ink-muted">Saisissez les trois cotes d’un même match.</p>
                </div>
            </div>

            <form method="GET" action="{{ route('odds.index') }}" class="grid grid-cols-1 sm:grid-cols-4 gap-4 items-end text-xs">
                <div>
                    <label for="odds_home" class="block text-ink-muted mb-1">Cote 1 (Domicile)</label>
                    <input id="odds_home" type="number" step="0.01" min="1.01" name="odds_home" value="{{ request('odds_home', '2.15') }}" required class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>
                <div>
                    <label for="odds_draw" class="block text-ink-muted mb-1">Cote N (Nul)</label>
                    <input id="odds_draw" type="number" step="0.01" min="1.01" name="odds_draw" value="{{ request('odds_draw', '3.45') }}" required class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>
                <div>
                    <label for="odds_away" class="block text-ink-muted mb-1">Cote 2 (Extérieur)</label>
                    <input id="odds_away" type="number" step="0.01" min="1.01" name="odds_away" value="{{ request('odds_away', '3.60') }}" required class="w-full bg-element border border-line rounded px-3 py-2 text-ink mono focus:border-bronze focus:outline-none">
                </div>
                <div>
                    <div class="flex gap-2 items-end">
                        <details class="flex-1">
                            <summary class="cursor-pointer text-ink-muted mb-1">Méthode avancée</summary>
                            <label for="devig_method" class="block text-ink-muted mb-1">Méthode de calcul</label>
                            <select id="devig_method" name="devig_method" class="w-full bg-element border border-line rounded px-2 py-2 text-ink mono focus:border-bronze focus:outline-none">
                                <option value="shin" {{ request('devig_method', 'shin') === 'shin' ? 'selected' : '' }}>Shin</option>
                                <option value="power" {{ request('devig_method') === 'power' ? 'selected' : '' }}>Puissance</option>
                                <option value="proportional" {{ request('devig_method') === 'proportional' ? 'selected' : '' }}>Proportionnelle</option>
                            </select>
                        </details>
                        <button type="submit" class="bg-bronze text-canvas font-bold px-4 py-2 rounded hover:bg-bronze-soft transition-colors">
                            Comparer
                        </button>
                    </div>
                </div>
            </form>

            @if($calculatorResult)
                <div class="p-4 rounded bg-element border border-line grid grid-cols-1 md:grid-cols-4 gap-4 text-xs mono">
                    <div>
                        <span class="text-ink-muted">Marge retirée :</span>
                        <div class="text-base font-bold text-danger mt-0.5">{{ number_format($calculatorResult['overround'] * 100, 2) }}%</div>
                    </div>
                    <div>
                        <span class="text-ink-muted">Issue 1 (Sans Marge) :</span>
                        <div class="text-base font-bold text-success mt-0.5">
                            {{ round($calculatorResult['true_probabilities'][0] * 100, 1) }}% (Cote {{ $calculatorResult['fair_odds'][0] }})
                        </div>
                    </div>
                    <div>
                        <span class="text-ink-muted">Issue N (Sans Marge) :</span>
                        <div class="text-base font-bold text-ink mt-0.5">
                            {{ round($calculatorResult['true_probabilities'][1] * 100, 1) }}% (Cote {{ $calculatorResult['fair_odds'][1] }})
                        </div>
                    </div>
                    <div>
                        <span class="text-ink-muted">Issue 2 (Sans Marge) :</span>
                        <div class="text-base font-bold text-success mt-0.5">
                            {{ round($calculatorResult['true_probabilities'][2] * 100, 1) }}% (Cote {{ $calculatorResult['fair_odds'][2] }})
                        </div>
                    </div>
                </div>
            @endif
        </div>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Évolution du marché sans marge ({{ count($oddsMovements) }})</summary>
            <div class="pt-4 space-y-3">
                <div>
                    <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono">Ouverture → dernière cote</h2>
                    <p class="text-[11px] text-ink-muted mt-1">Les probabilités de marché sont recalculées après retrait de la marge. Un écart positif signifie que le modèle estime l’issue plus probable que le marché.</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[900px] text-left text-xs">
                        <thead class="bg-card text-ink-muted border-b border-line mono text-[11px]">
                            <tr>
                                <th class="py-2.5 px-3">Rencontre</th>
                                <th class="py-2.5 px-3">Issue · bookmaker</th>
                                <th class="py-2.5 px-3 text-center">Cotes ouverture → actuelle</th>
                                <th class="py-2.5 px-3 text-center">Marché sans marge</th>
                                <th class="py-2.5 px-3 text-center">Variation</th>
                                <th class="py-2.5 px-3 text-center">Modèle</th>
                                <th class="py-2.5 px-3 text-center">Écart modèle / marché</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @forelse($oddsMovements as $movement)
                                <tr class="hover:bg-panel">
                                    <td class="py-2.5 px-3">
                                        <div class="font-semibold text-ink">{{ $movement['match']->homeTeam->short_name }} vs {{ $movement['match']->awayTeam->short_name }}</div>
                                        <div class="text-[10px] text-ink-muted">{{ $movement['match']->league->name ?? 'Football' }}</div>
                                    </td>
                                    <td class="py-2.5 px-3 text-ink">{{ $movement['selection_label'] }}<small class="block text-ink-muted">{{ $movement['bookmaker'] }}</small></td>
                                    <td class="py-2.5 px-3 text-center mono">{{ number_format($movement['opening_odds'], 2) }} → {{ number_format($movement['current_odds'], 2) }}<small class="block text-ink-muted">{{ \Carbon\Carbon::createFromTimestampUTC($movement['current_at'])->timezone('Africa/Douala')->format('d/m H:i') }} WAT</small></td>
                                    <td class="py-2.5 px-3 text-center mono">{{ number_format($movement['opening_probability'] * 100, 1) }}% → {{ number_format($movement['current_probability'] * 100, 1) }}%</td>
                                    <td class="py-2.5 px-3 text-center mono {{ $movement['market_movement'] <= 0 ? 'text-success' : 'text-danger' }}">{{ $movement['market_movement'] > 0 ? '+' : '' }}{{ number_format($movement['market_movement'] * 100, 1) }} pts</td>
                                    <td class="py-2.5 px-3 text-center mono">{{ number_format($movement['model_probability'] * 100, 1) }}%</td>
                                    <td class="py-2.5 px-3 text-center mono font-bold {{ $movement['model_market_edge'] >= 0 ? 'text-success' : 'text-danger' }}">{{ $movement['model_market_edge'] > 0 ? '+' : '' }}{{ number_format($movement['model_market_edge'] * 100, 1) }} pts</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="py-6 text-center text-ink-muted">Les variations apparaîtront après plusieurs relevés complets des trois issues d’un même bookmaker.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </details>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Comparaisons détaillées ({{ count($valueOpportunities) }})</summary>
            <div class="pt-4">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                        <span class="w-1.5 h-3 bg-success rounded-full"></span>
                        Tableau d'Écarts et Valeur Supposée (EV)
                    </h2>
                    <p class="text-[11px] text-ink-muted">Seuls les écarts respectant la qualité minimale et la fraîcheur des cotes sont listés.</p>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[700px] text-left text-xs">
                    <thead class="bg-card text-ink-muted border-b border-line mono text-[11px]">
                        <tr>
                            <th class="py-2.5 px-3">Rencontre</th>
                            <th class="py-2.5 px-3">Sélection</th>
                            <th class="py-2.5 px-3 text-center">Cote Marché</th>
                            <th class="py-2.5 px-3 text-center">Cote Juste Modèle</th>
                            <th class="py-2.5 px-3 text-center">Probabilité Modèle</th>
                            <th class="py-2.5 px-3 text-center">Marché sans marge</th>
                            <th class="py-2.5 px-3 text-center">Écart modèle</th>
                            <th class="py-2.5 px-3 text-center">Espérance (EV)</th>
                            <th class="py-2.5 px-3 text-center">Robustesse</th>
                            <th class="py-2.5 px-3 text-right">Paper Trading</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse($valueOpportunities as $vo)
                            <tr class="hover:bg-panel transition-colors">
                                <td class="py-3 px-3">
                                    <div class="font-bold text-ink">{{ $vo['match']->homeTeam->name }} vs {{ $vo['match']->awayTeam->name }}</div>
                                    <div class="text-[10px] text-ink-muted mono">{{ $vo['match']->match_date_utc->timezone('Africa/Douala')->translatedFormat('d M H:i') }} WAT</div>
                                </td>
                                <td class="py-3 px-3 font-semibold text-ink">{{ $vo['selection_label'] }}</td>
                                <td class="py-3 px-3 text-center font-bold text-ink mono">{{ $vo['market_odds'] }}</td>
                                <td class="py-3 px-3 text-center text-success mono font-bold">{{ $vo['fair_odds'] }}</td>
                                <td class="py-3 px-3 text-center mono">{{ round($vo['model_prob'] * 100, 1) }}%</td>
                                <td class="py-3 px-3 text-center mono">{{ round($vo['market_prob'] * 100, 1) }}%</td>
                                <td class="py-3 px-3 text-center mono font-bold {{ $vo['model_market_edge'] >= 0 ? 'text-success' : 'text-danger' }}">{{ $vo['model_market_edge'] > 0 ? '+' : '' }}{{ number_format($vo['model_market_edge'] * 100, 1) }} pts</td>
                                <td class="py-3 px-3 text-center font-bold text-success mono">+{{ $vo['ev_pct'] }}%</td>
                                <td class="py-3 px-3 text-center">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $vo['classification'] === 'robuste' ? 'bg-success/20 text-success border border-success/40' : 'bg-bronze/20 text-bronze border border-bronze/40' }}">
                                        {{ $vo['classification'] }}
                                    </span>
                                </td>
                                <td class="py-3 px-3 text-right">
                                    <form method="POST" action="{{ route('odds.paper-bet') }}">
                                        @csrf
                                        <input type="hidden" name="match_id" value="{{ $vo['match']->id }}">
                                        <input type="hidden" name="market" value="1N2">
                                        <input type="hidden" name="selection" value="{{ $vo['selection_code'] }}">
                                        <input type="hidden" name="odds_snapshot_id" value="{{ $vo['odds_snapshot_id'] }}">
                                        <button type="submit" class="px-2.5 py-1 rounded bg-element border border-line hover:border-bronze text-[11px] text-bronze font-semibold transition-colors">
                                            + Suivre (1u)
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="py-6 text-center text-ink-muted">
                                    Aucun écart significatif détecté sur les rencontres à venir.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="p-3 rounded bg-canvas border border-line text-[10px] text-ink-muted">
                <strong class="text-bronze">Clause de transparence :</strong> Un écart n'est classé comme <strong class="text-success">« robuste »</strong> que si l'espérance mathématique reste strictement positive même en considérant la borne basse de l'intervalle de crédibilité à 80%.
            </div>
            </div>
        </details>

        <details class="border-t border-line pt-3">
            <summary class="cursor-pointer text-sm font-semibold text-ink-muted hover:text-ink">Historique des simulations ({{ $totalBets }})</summary>
            <div class="pt-4">
            <h2 class="text-sm font-bold text-ink uppercase tracking-wider mono flex items-center gap-2">
                <span class="w-1.5 h-3 bg-ink-muted rounded-full"></span>
                Journal des Pronostics Virtuels (Paper Trading)
            </h2>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[700px] text-left text-xs">
                    <thead class="bg-card text-ink-muted border-b border-line mono text-[11px]">
                        <tr>
                            <th class="py-2 px-3">Date Prise</th>
                            <th class="py-2 px-3">Match</th>
                            <th class="py-2 px-3">Sélection</th>
                            <th class="py-2 px-3 text-center">Cote Prise</th>
                            <th class="py-2 px-3 text-center">Cote Clôture</th>
                            <th class="py-2 px-3 text-center">Mise</th>
                            <th class="py-2 px-3 text-center">CLV sans marge</th>
                            <th class="py-2 px-3 text-center">Statut</th>
                            <th class="py-2 px-3 text-right">Profit Virtuel</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line mono">
                        @forelse($paperBets as $b)
                            <tr>
                                <td class="py-2.5 px-3 text-ink-muted">{{ $b->placed_at_utc->format('d/m H:i') }}</td>
                                <td class="py-2.5 px-3 font-semibold text-ink">{{ $b->match->homeTeam->short_name }} vs {{ $b->match->awayTeam->short_name }}</td>
                                <td class="py-2.5 px-3 text-bronze">{{ $b->selection }}</td>
                                <td class="py-2.5 px-3 text-center font-bold text-ink">{{ $b->placed_odds }}</td>
                                <td class="py-2.5 px-3 text-center">{{ $b->closing_odds !== null ? number_format($b->closing_odds, 2) : '—' }}</td>
                                <td class="py-2.5 px-3 text-center">{{ $b->stake_units }} u</td>
                                <td class="py-2.5 px-3 text-center {{ $b->clv === null ? 'text-ink-muted' : ($b->clv >= 0 ? 'text-success' : 'text-danger') }}">{{ $b->clv !== null ? (($b->clv > 0 ? '+' : '').number_format($b->clv * 100, 1).'%') : '—' }}</td>
                                <td class="py-2.5 px-3 text-center">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold {{ $b->status === 'WON' ? 'bg-success/20 text-success' : ($b->status === 'LOST' ? 'bg-danger/20 text-danger' : 'bg-element text-ink-muted') }}">
                                        {{ $b->status }}
                                    </span>
                                </td>
                                <td class="py-2.5 px-3 text-right font-bold {{ $b->virtual_profit > 0 ? 'text-success' : 'text-ink-muted' }}">
                                    {{ $b->virtual_profit !== null ? ($b->virtual_profit > 0 ? "+{$b->virtual_profit}u" : "{$b->virtual_profit}u") : 'En cours' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="py-6 text-center text-ink-muted">
                                    Aucun pronostic virtuel n'a encore été enregistré.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($paperBets->hasPages())
                <div class="pt-4">
                    {{ $paperBets->links() }}
                </div>
            @endif

            <div class="text-[11px] text-ink-muted italic text-center pt-2">
                Rappel méthodologique (CDC 25.7) : Un échantillon de moins de 1 000 pronostics n'est pas statistiquement concluant pour valider un rendement financier.
            </div>
            </div>
        </details>
    </div>
</x-app-layout>
