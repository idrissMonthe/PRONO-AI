<x-app-layout>
    <div class="lab-page">
        <header class="lab-masthead">
            <div class="lab-masthead-copy">
                <p class="hm-kicker">Suivi du modèle · Africa/Douala</p>
                <h1>Performance des pronostics <span class="lab-serif">ce que le modèle a réellement produit.</span></h1>
                <p class="lab-deck">Chaque snapshot est comparé au résultat réel après la synchronisation football-data.org.</p>
            </div>
            <aside class="lab-masthead-meta" aria-label="Synthèse">
                <dl class="lab-meta-list">
                    <div>
                        <dt>Évaluations</dt>
                        <dd class="lab-meta-value">{{ $total }}</dd>
                    </div>
                    <div>
                        <dt>Taux global</dt>
                        <dd class="lab-meta-value">{{ $rate !== null ? $rate.'%' : '—' }}</dd>
                    </div>
                </dl>
            </aside>
        </header>

        <section class="pf-stats" aria-label="Résultats globaux">
            <div class="pf-stat">
                <strong>{{ $total }}</strong>
                <span>Évaluations</span>
            </div>
            <div class="pf-stat">
                <strong class="lab-pos">{{ $won }}</strong>
                <span>Réussies</span>
            </div>
            <div class="pf-stat">
                <strong class="lab-neg">{{ $lost }}</strong>
                <span>Manquées</span>
            </div>
            <div class="pf-stat">
                <strong>{{ $rate !== null ? $rate.'%' : '—' }}</strong>
                <span>Taux global</span>
            </div>
        </section>

        <section class="lab-section" aria-labelledby="pf-markets-title">
            <div class="lab-head">
                <div class="lab-head-ing">
                    <p class="hm-kicker">Marchés</p>
                    <h2 id="pf-markets-title">Réussite par marché</h2>
                </div>
            </div>
            <div class="lab-grid-4" style="margin-top:14px">
                @forelse($marketStats as $stat)
                    <div class="pf-card">
                        <span>{{ $stat['market'] }}</span>
                        <strong>{{ $stat['rate'] !== null ? $stat['rate'].'%' : 'Échantillon insuffisant' }}</strong>
                        <small>{{ $stat['won'] }}/{{ $stat['total'] }} réglées</small>
                    </div>
                @empty
                    <div class="lab-empty" style="grid-column:1/-1">
                        <p>Les statistiques apparaîtront après le premier match terminé avec une prédiction officielle.</p>
                    </div>
                @endforelse
            </div>
        </section>

        <section class="lab-section" aria-labelledby="pf-coverage-title">
            <div class="lab-head">
                <div class="lab-head-ing">
                    <p class="hm-kicker">Apprentissage hybride</p>
                    <h2 id="pf-coverage-title">Couverture des analyses</h2>
                    <p class="lab-sub">Les matchs restent comptés même lorsque Python ou l’IA ne peuvent pas publier de sélection.</p>
                </div>
            </div>
            <div class="lab-grid-3" style="margin-top:14px">
                <div class="pf-card"><span>Matchs suivis</span><strong>{{ $hybridCoverage['matches'] }}</strong><small>calendrier total</small></div>
                <div class="pf-card"><span>Python prêt</span><strong>{{ $hybridCoverage['python_ready'] }}</strong><small>analyse statistique</small></div>
                <div class="pf-card"><span>IA assistée</span><strong>{{ $hybridCoverage['ai_assisted'] }}</strong><small>Python sous-couvert</small></div>
                <div class="pf-card"><span>Hybrides</span><strong>{{ $hybridCoverage['hybrid_ready'] }}</strong><small>Python + IA</small></div>
                <div class="pf-card"><span>Données limitées</span><strong>{{ $hybridCoverage['limited_data'] }}</strong><small>sans publication fiable</small></div>
                <div class="pf-card"><span>Origine IA</span><strong>{{ $hybridCoverage['ai_predictions'] }}</strong><small>estimations non calibrées</small></div>
            </div>
        </section>

        @if($calibrationStats->isNotEmpty())
            <section class="lab-section" aria-labelledby="pf-cal-title">
                <div class="lab-head">
                    <div class="lab-head-ing">
                        <p class="hm-kicker">Calibration</p>
                        <h2 id="pf-cal-title">Erreur de calibration (ECE)</h2>
                    </div>
                </div>
                <div class="lab-grid-4" style="margin-top:14px">
                    @foreach($calibrationStats->take(8) as $stat)
                        <div class="pf-card">
                            <span>{{ $stat['market'] }}</span>
                            <strong>ECE {{ $stat['ece'] !== null ? number_format($stat['ece'] * 100, 1) : '—' }}%</strong>
                            <small>{{ $stat['sample_size'] }} obs. · Brier {{ $stat['brier'] ?? '—' }} · {{ $stat['model'] }}</small>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="lab-section" aria-label="Évaluations détaillées">
            <form method="GET" class="pf-filter">
                <div class="lab-field">
                    <label for="pf-status">Statut</label>
                    <select id="pf-status" name="status">
                        <option value="">Tous</option>
                        <option value="WON" @selected(request('status') === 'WON')>Réussis</option>
                        <option value="LOST" @selected(request('status') === 'LOST')>Manqués</option>
                    </select>
                </div>
                <div class="lab-field">
                    <label for="pf-market">Marché</label>
                    <select id="pf-market" name="market">
                        <option value="">Tous les marchés</option>
                        @foreach($marketStats as $stat)
                            <option value="{{ $stat['market'] }}" @selected(request('market') === $stat['market'])>{{ $stat['market'] }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="lab-btn" type="submit">Filtrer</button>
                @if(request()->hasAny(['status', 'market']))
                    <a href="{{ route('performance.index') }}" class="lab-back">Réinitialiser</a>
                @endif
            </form>

            <div class="pf-list">
                @forelse($evaluations as $evaluation)
                    <a href="{{ route('matches.show', $evaluation->match_id) }}" class="pf-row">
                        <span class="pf-row-when">
                            {{ $evaluation->match->match_date_utc->timezone('Africa/Douala')->format('d M Y · H:i') }}
                            <small>{{ $evaluation->market_group }} · {{ $evaluation->match->league->name ?? 'Football' }}</small>
                        </span>
                        <span class="pf-row-main">
                            <p class="pf-row-teams">
                                {{ $evaluation->match->homeTeam->short_name }}
                                <b>{{ $evaluation->match->home_score }}–{{ $evaluation->match->away_score }}</b>
                                {{ $evaluation->match->awayTeam->short_name }}
                            </p>
                            <small>{{ $evaluation->predicted_label }} · {{ round($evaluation->predicted_probability * 100) }}%</small>
                        </span>
                        <span class="lab-badge {{ $evaluation->status === 'WON' ? 'is-ok' : 'is-bad' }}">
                            {{ $evaluation->status === 'WON' ? 'Réussi' : 'Manqué' }}
                        </span>
                    </a>
                @empty
                    <div class="lab-empty" style="border:0; border-bottom:1px solid var(--hm-rule)">
                        <p>Aucune évaluation ne correspond à ces filtres.</p>
                    </div>
                @endforelse
            </div>

            <div style="padding-top:18px">
                {{ $evaluations->links() }}
            </div>
        </section>

        <p class="lab-note">
            <strong>Pour l’entraînement</strong>
            <span>Ces résultats servent à mesurer la calibration du modèle. Ils ne garantissent pas les prochains pronostics.</span>
        </p>
    </div>
</x-app-layout>
