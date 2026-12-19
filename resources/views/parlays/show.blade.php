<x-app-layout>
    <div class="lab-page">
        <header class="lab-masthead">
            <div class="lab-masthead-copy">
                <p class="hm-kicker">Combiné probaliste · Africa/Douala</p>
                <h1>{{ $parlay->title }} <span class="lab-serif">{{ $parlay->selections_count }} sélection(s) évaluée(s) par le modèle.</span></h1>
                <p class="lab-deck">
                    Modèle {{ $parlay->model_version }} · évalué pour le {{ \Carbon\Carbon::parse($parlay->date_for)->translatedFormat('d F Y') }} (Africa/Douala).
                    @php
                        $latestOddsStamp = collect($parlay->selections_json ?? [])
                            ->pluck('odds_updated_at')
                            ->filter()
                            ->map(fn ($value) => \Carbon\Carbon::parse($value)->timezone('Africa/Douala'))
                            ->sortDesc()
                            ->first();
                    @endphp
                </p>
                <p class="lab-kicker-meta" style="margin-top:10px">
                    @if($latestOddsStamp)
                        Cotes relevées à {{ $latestOddsStamp->format('H:i') }} (WAT)
                    @else
                        Cotes du modèle, sans relevé bookmaker horodaté
                    @endif
                </p>
            </div>
            <aside class="lab-masthead-actions">
                <span class="lab-badge {{ $parlay->risk_level === 'MODERE' ? 'is-ok' : ($parlay->risk_level === 'EQUILIBRE' ? 'is-warn' : 'is-bad') }}">{{ $parlay->risk_level }}</span>
                <a href="{{ route('parlays.index', ['date' => \Carbon\Carbon::parse($parlay->date_for)->toDateString()]) }}" class="lab-back">← Retour aux combinés</a>
            </aside>
        </header>

        <section class="pl-show-stats" aria-label="Métriques du combiné">
            <div class="pf-card">
                <span>Cote totale</span>
                <strong>{{ number_format($parlay->combined_odds, 2) }}</strong>
            </div>
            <div class="pf-card">
                <span>Chances modèle</span>
                <strong class="lab-pos">{{ round($parlay->combined_prob * 100, 1) }}%</strong>
                <small>Produit sous hypothèse d’indépendance</small>
            </div>
            <div class="pf-card">
                <span>Indice risque</span>
                <strong class="lab-ochre">{{ $parlay->risk_score }}/10</strong>
            </div>
            <div class="pf-card">
                <span>Statut</span>
                <strong>{{ $parlay->status }}</strong>
            </div>
        </section>

        <section class="pl-card" aria-labelledby="pl-show-sels-title">
            <div class="pl-card-head">
                <div>
                    <p class="hm-kicker" style="color:var(--hm-ochre-ink)">Composition</p>
                    <h2 id="pl-show-sels-title" style="margin:8px 0 0; font-family:'Archivo',sans-serif; font-size:clamp(1.3rem,2vw,1.7rem); font-weight:800; letter-spacing:-.035em">Sélections incluses</h2>
                </div>
            </div>
            <ul class="pl-sels">
                @foreach(($parlay->selections_json ?? []) as $sel)
                    <li class="pl-sel">
                        <div>
                            <div class="pl-sel-meta">
                                <span>{{ $sel['league'] ?? 'Ligue' }}</span>
                                @if(!empty($sel['match_date_utc']))
                                    <span>·</span>
                                    <span>{{ \Carbon\Carbon::parse($sel['match_date_utc'])->timezone('Africa/Douala')->translatedFormat('d M H:i') }} WAT</span>
                                @endif
                            </div>
                            <strong class="pl-sel-match">{{ $sel['match_label'] ?? 'Rencontre' }}</strong>
                        </div>
                        <div class="pl-sel-figures">
                            <div>
                                <span>Sélection</span>
                                <strong class="lab-ochre">{{ $sel['selection_label'] ?? '—' }}</strong>
                            </div>
                            <div>
                                <span>Probabilité modèle</span>
                                <strong>{{ $sel['model_prob_pct'] ?? '—' }}%</strong>
                            </div>
                            <div>
                                <span>{{ ($sel['price_basis'] ?? 'bookmaker') === 'model_fair' ? 'Cote juste modèle' : 'Cote marché' }}</span>
                                <strong>{{ isset($sel['odds']) ? number_format($sel['odds'], 2) : '—' }}</strong>
                                @if(!empty($sel['odds_updated_at']))
                                    <small>relevée {{ \Carbon\Carbon::parse($sel['odds_updated_at'])->timezone('Africa/Douala')->format('d/m H:i') }}</small>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>

        @if(!empty($parlay->ai_analysis))
            <section class="lab-panel pl-ai" style="margin:0">
                <strong>Analyse du risque — {{ $parlay->ai_model_used }}</strong>
                <p>{{ $parlay->ai_analysis }}</p>
            </section>
        @endif

        <p class="lab-note">
            <strong>À retenir</strong>
            <span>Les scénarios de marchés alternatifs utilisent les probabilités du modèle ; leurs cotes sont théoriques. Aucune issue n’est garantie.</span>
        </p>
    </div>
</x-app-layout>
