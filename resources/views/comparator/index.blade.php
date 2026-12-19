<x-app-layout>
    <div class="lab-page">
        <header class="lab-masthead">
            <div class="lab-masthead-copy">
                <p class="hm-kicker">Comparateur · Africa/Douala</p>
                <h1>Comparer deux équipes <span class="lab-serif">forme récente, forces et confrontation.</span></h1>
                <p class="lab-deck">Compare leurs résultats récents ou essaye un match simulé. La simulation est temporaire et ne modifie pas les analyses enregistrées.</p>
            </div>
            <aside class="lab-masthead-meta" aria-label="Sélection courante">
                <dl class="lab-meta-list">
                    @if($teamA && $teamB)
                        <div>
                            <dt>Domicile</dt>
                            <dd>{{ $teamA->short_name }}</dd>
                        </div>
                        <div>
                            <dt>Adversaire</dt>
                            <dd>{{ $teamB->short_name }}</dd>
                        </div>
                    @else
                        <div>
                            <dt>Équipes</dt>
                            <dd>{{ $teams->count() }} disponibles</dd>
                        </div>
                    @endif
                </dl>
            </aside>
        </header>

        <section class="lab-section" aria-labelledby="cmp-form-title">
            <div class="lab-head">
                <div class="lab-head-ing">
                    <p class="hm-kicker">Sélection</p>
                    <h2 id="cmp-form-title">Choisir les deux équipes</h2>
                </div>
            </div>
            <form method="GET" action="{{ route('comparator.index') }}" class="lab-panel cmp-form" style="margin-top:16px">
                <div class="lab-field">
                    <label for="team_a">Équipe à domicile</label>
                    <select id="team_a" name="team_a" onchange="this.form.submit()">
                        @foreach($teams as $t)
                            <option value="{{ $t->id }}" {{ $teamA && $teamA->id == $t->id ? 'selected' : '' }}>{{ $t->name }} ({{ $t->short_name }})</option>
                        @endforeach
                    </select>
                </div>

                <div class="lab-field">
                    <label for="team_b">Équipe adverse</label>
                    <select id="team_b" name="team_b" onchange="this.form.submit()">
                        @foreach($teams as $t)
                            <option value="{{ $t->id }}" {{ $teamB && $teamB->id == $t->id ? 'selected' : '' }}>{{ $t->name }} ({{ $t->short_name }})</option>
                        @endforeach
                    </select>
                </div>

                <div class="cmp-form-actions">
                    <label class="cmp-check">
                        <input type="checkbox" name="is_neutral" value="1" {{ request('is_neutral') ? 'checked' : '' }} onchange="this.form.submit()">
                        <span>Terrain neutre</span>
                    </label>
                    <button type="submit" class="lab-btn">Comparer</button>
                </div>
            </form>
        </section>

        @if($teamA && $teamB)
            <section aria-label="Comparaison des équipes" class="lab-grid-3">
                <!-- Carte Équipe A -->
                <article class="lab-panel">
                    <div class="cmp-card-head">
                        <h2>{{ $teamA->name }}</h2>
                        <span>{{ $teamA->country }}</span>
                    </div>
                    <div style="margin-top:8px">
                        <div class="cmp-stat">
                            <span>Rating Élo</span>
                            <strong>{{ $teamA->ratings->first()->elo_rating ?? 1750 }}</strong>
                        </div>
                        <div class="cmp-stat">
                            <span>Force offensive (att)</span>
                            <strong class="lab-pos">+{{ round(($teamA->ratings->first()->attack_strength ?? 1.25) * 10, 1) }}%</strong>
                        </div>
                        <div class="cmp-stat">
                            <span>Solidité défensive (def)</span>
                            <strong class="lab-pos">{{ $teamA->ratings->first()->defense_strength ?? 0.85 }}</strong>
                        </div>
                    </div>
                </article>

                <!-- Simulation Fictive Centrale -->
                <article class="lab-panel cmp-sim">
                    <p class="hm-kicker" style="justify-content:center; color:var(--hm-ochre-ink)">Simulation</p>
                    <p class="lab-sub" style="margin:8px auto 0">Essai temporaire, non enregistré.</p>

                    @if($simulation)
                        <p class="lab-kicker-meta" style="margin-top:16px">Chances des trois résultats</p>
                        <div class="cmp-sim-probs">
                            <div>
                                <strong class="lab-pos">{{ round($simulation['probabilities']['home']['p'] * 100) }}%</strong>
                                <span>{{ $teamA->short_name }}</span>
                            </div>
                            <div>
                                <strong>{{ round($simulation['probabilities']['draw']['p'] * 100) }}%</strong>
                                <span>Nul</span>
                            </div>
                            <div>
                                <strong class="lab-neg">{{ round($simulation['probabilities']['away']['p'] * 100) }}%</strong>
                                <span>{{ $teamB->short_name }}</span>
                            </div>
                        </div>

                        <p class="lab-sub" style="margin-top:16px">
                            Score le plus probable :
                            <strong class="lab-ochre" style="font-family:'Archivo',sans-serif">{{ $simulation['top_scores'][0]['score'] ?? '1-1' }}</strong>
                        </p>
                    @endif

                    <p class="lab-kicker-meta" style="margin-top:16px">Cette simulation ne modifie pas l’analyse enregistrée.</p>
                </article>

                <!-- Carte Équipe B -->
                <article class="lab-panel">
                    <div class="cmp-card-head">
                        <h2>{{ $teamB->name }}</h2>
                        <span>{{ $teamB->country }}</span>
                    </div>
                    <div style="margin-top:8px">
                        <div class="cmp-stat">
                            <span>Rating Élo</span>
                            <strong>{{ $teamB->ratings->first()->elo_rating ?? 1720 }}</strong>
                        </div>
                        <div class="cmp-stat">
                            <span>Force offensive (att)</span>
                            <strong class="lab-neg">+{{ round(($teamB->ratings->first()->attack_strength ?? 1.15) * 10, 1) }}%</strong>
                        </div>
                        <div class="cmp-stat">
                            <span>Solidité défensive (def)</span>
                            <strong class="lab-neg">{{ $teamB->ratings->first()->defense_strength ?? 1.05 }}</strong>
                        </div>
                    </div>
                </article>
            </section>

            <!-- Historique des confrontations -->
            <section class="lab-section" aria-labelledby="cmp-h2h-title">
                <div class="lab-head">
                    <div class="lab-head-ing">
                        <p class="hm-kicker">Confrontations</p>
                        <h2 id="cmp-h2h-title">Rencontres précédentes</h2>
                    </div>
                </div>
                <div style="margin-top:8px">
                    @forelse($h2hMatches as $hm)
                        <div class="cmp-h2h-row">
                            <time>{{ $hm->match_date_utc->timezone('Africa/Douala')->translatedFormat('d M Y') }}</time>
                            <span>{{ $hm->homeTeam->name }} vs {{ $hm->awayTeam->name }}</span>
                            <span class="cmp-h2h-score">{{ $hm->home_score }} - {{ $hm->away_score }}</span>
                        </div>
                    @empty
                        <p class="lab-text">Aucune confrontation directe enregistrée dans la base.</p>
                    @endforelse
                </div>
            </section>
        @endif

        <p class="lab-note">
            <strong>À retenir</strong>
            <span>Une probabilité est une estimation, jamais une certitude. Vérifie les cotes auprès du bookmaker avant toute décision.</span>
        </p>
    </div>
</x-app-layout>
