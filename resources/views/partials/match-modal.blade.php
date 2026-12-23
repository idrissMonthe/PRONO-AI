<!-- Modal Overlay d'Analyse Complète de Match (4 Onglets) -->
<div id="match-modal-overlay" class="fixed inset-0 z-50 hidden overflow-y-auto bg-black/80 backdrop-blur-sm transition-opacity duration-200" aria-hidden="true" aria-labelledby="modal-title" role="dialog" aria-modal="true">
    <h2 id="modal-title" class="sr-only">Analyse du match</h2>
    <div class="flex min-h-screen items-center justify-center p-2 sm:p-4 md:p-6 text-center">
        <!-- Conteneur principal du modal -->
        <div id="match-modal-card" class="relative w-full max-w-4xl transform rounded-xl bg-canvas border border-line text-left shadow-2xl transition-[opacity,transform] overflow-hidden flex flex-col max-h-[92vh]">
            
            <!-- En-tête Fixe du Modal -->
            <div class="px-5 py-4 border-b border-line bg-card flex items-center justify-between shrink-0">
                <div class="flex items-center gap-2.5">
                    <span id="modal-league-badge" class="px-2 py-0.5 rounded text-[10px] font-bold bg-element text-bronze border border-line mono">
                        Compétition
                    </span>
                    <span id="modal-match-date" class="text-xs text-ink-muted mono">
                        Date & Heure (WAT)
                    </span>
                    <span id="modal-source-badge" class="hidden sm:inline-block text-[10px] text-ink-muted/70 mono">
                        · Source : <span id="modal-data-source" class="text-ink">football-data.org</span>
                    </span>
                </div>

                <div class="flex items-center gap-2">
                    <a id="modal-full-link" href="#" class="px-2.5 py-1 rounded bg-element hover:bg-line text-[11px] text-bronze mono transition-colors hidden sm:inline-block">
                        Plein écran ↗
                    </a>
                    <button id="modal-close-btn" type="button" onclick="closeMatchModal()" class="rounded-lg p-1.5 text-ink-muted hover:text-ink hover:bg-element transition-colors cursor-pointer" aria-label="Fermer">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                </div>
            </div>

            <!-- Bannière du Match : Équipes & Score / Statut -->
            <div class="px-6 py-4 bg-card/60 border-b border-line/60 shrink-0">
                <div class="grid grid-cols-1 md:grid-cols-3 items-center gap-4">
                    <!-- Domicile -->
                    <div class="text-center md:text-right">
                        <div id="modal-home-name" class="text-lg sm:text-xl font-black text-ink tracking-tight">Domicile</div>
                        <div class="text-[11px] text-ink-muted mt-0.5">
                            Forme : <span id="modal-home-form" class="mono font-semibold text-success">--</span>
                            <span id="modal-home-elo-wrap" class="hidden"> · Elo : <span id="modal-home-elo" class="mono text-bronze">--</span></span>
                        </div>
                        <div class="text-xs font-bold text-success mono mt-0.5">
                            xG : <span id="modal-home-xg">--</span>
                        </div>
                    </div>

                    <!-- Centre : Score ou VS -->
                    <div class="flex flex-col items-center justify-center text-center py-1">
                        <div id="modal-score-badge" class="text-2xl sm:text-3xl font-extrabold mono text-bronze tracking-wider px-4 py-0.5 rounded bg-canvas border border-line">
                            VS
                        </div>
                        <div id="modal-status-text" class="text-[10px] text-ink-muted mono mt-1 uppercase tracking-widest">
                            PROGRAMMÉ
                        </div>
                    </div>

                    <!-- Extérieur -->
                    <div class="text-center md:text-left">
                        <div id="modal-away-name" class="text-lg sm:text-xl font-black text-ink tracking-tight">Extérieur</div>
                        <div class="text-[11px] text-ink-muted mt-0.5">
                            Forme : <span id="modal-away-form" class="mono font-semibold text-success">--</span>
                            <span id="modal-away-elo-wrap" class="hidden"> · Elo : <span id="modal-away-elo" class="mono text-bronze">--</span></span>
                        </div>
                        <div class="text-xs font-bold text-danger mono mt-0.5">
                            xG : <span id="modal-away-xg">--</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Barre de Navigation des Onglets -->
            <div role="tablist" aria-label="Sections de l’analyse" class="px-5 bg-card border-b border-line flex items-center gap-1 sm:gap-3 overflow-x-auto shrink-0 text-xs font-semibold mono">
                <button type="button" role="tab" aria-selected="true" aria-controls="modal-tab-content-pronostic" tabindex="0" onclick="switchModalTab('pronostic')" id="tab-btn-pronostic" class="modal-tab-btn py-3 px-3 border-b-2 border-bronze text-bronze flex items-center gap-1.5 transition-colors cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                    <span>1. Pronostic</span>
                </button>
                <button type="button" role="tab" aria-selected="false" aria-controls="modal-tab-content-cotes" tabindex="-1" onclick="switchModalTab('cotes')" id="tab-btn-cotes" class="modal-tab-btn py-3 px-3 border-b-2 border-transparent text-ink-muted hover:text-ink flex items-center gap-1.5 transition-colors cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span>2. Cotes</span>
                </button>
                <button type="button" role="tab" aria-selected="false" aria-controls="modal-tab-content-forme" tabindex="-1" onclick="switchModalTab('forme')" id="tab-btn-forme" class="modal-tab-btn py-3 px-3 border-b-2 border-transparent text-ink-muted hover:text-ink flex items-center gap-1.5 transition-colors cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                    <span>3. Forme</span>
                </button>
            </div>

            <!-- Zone de Chargement -->
            <div id="modal-loading-spinner" class="p-12 text-center space-y-3">
                <div class="inline-block w-8 h-8 border-3 border-bronze border-t-transparent rounded-full animate-spin"></div>
                <div class="text-xs text-ink-muted mono">Chargement des analyses en direct...</div>
            </div>

            <!-- Corps Défilant du Modal (Contenu des Onglets) -->
            <div id="modal-body-content" class="p-5 overflow-y-auto space-y-5 hidden">
                
                <!-- ───────────────────────────────────────────────────────── -->
                <!-- ONGLET 1 : PRONOSTIC                                      -->
                <!-- ───────────────────────────────────────────────────────── -->
                <div id="modal-tab-content-pronostic" role="tabpanel" aria-labelledby="tab-btn-pronostic" tabindex="0" class="space-y-5">
                    <section id="modal-official-pick" class="hidden rounded-lg border border-bronze/50 bg-card-soft p-4" aria-live="polite">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-[11px] font-bold uppercase tracking-wider text-bronze mono">Pronostic officiel du modèle Python</div>
                            <div id="modal-official-meta" class="text-[10px] text-ink-muted mono"></div>
                        </div>
                        <div id="modal-official-selection" class="mt-2 text-base font-bold text-ink"></div>
                        <div id="modal-official-detail" class="mt-1 text-xs text-ink-muted"></div>
                        <div id="modal-official-coupon" class="mt-3"></div>
                    </section>

                    <!-- Résumé des 3 issues 1N2 -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <!-- Domicile (1) -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-2">
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-ink-muted font-medium" id="card-label-home">1 · Domicile</span>
                                <span class="text-[10px] px-1.5 py-0.5 rounded bg-element mono text-bronze" id="card-fair-home">@--</span>
                            </div>
                            <div class="text-2xl font-black mono text-success" id="card-prob-home">--%</div>
                            <div class="w-full bg-canvas h-1.5 rounded-full overflow-hidden">
                                <div id="card-bar-home" class="bg-success h-full" style="width: 0%"></div>
                            </div>
                            <div class="text-[10px] text-ink-muted mono flex justify-between pt-1 border-t border-line/40">
                                <span>Incertitude (CI80) :</span>
                                <span id="card-ci80-home" class="text-ink">--</span>
                            </div>
                        </div>

                        <!-- Match Nul (N) -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-2">
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-ink-muted font-medium">N · Match Nul</span>
                                <span class="text-[10px] px-1.5 py-0.5 rounded bg-element mono text-bronze" id="card-fair-draw">@--</span>
                            </div>
                            <div class="text-2xl font-black mono text-ink" id="card-prob-draw">--%</div>
                            <div class="w-full bg-canvas h-1.5 rounded-full overflow-hidden">
                                <div id="card-bar-draw" class="bg-ink h-full" style="width: 0%"></div>
                            </div>
                            <div class="text-[10px] text-ink-muted mono flex justify-between pt-1 border-t border-line/40">
                                <span>Incertitude (CI80) :</span>
                                <span id="card-ci80-draw" class="text-ink">--</span>
                            </div>
                        </div>

                        <!-- Extérieur (2) -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-2">
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-ink-muted font-medium" id="card-label-away">2 · Extérieur</span>
                                <span class="text-[10px] px-1.5 py-0.5 rounded bg-element mono text-bronze" id="card-fair-away">@--</span>
                            </div>
                            <div class="text-2xl font-black mono text-danger" id="card-prob-away">--%</div>
                            <div class="w-full bg-canvas h-1.5 rounded-full overflow-hidden">
                                <div id="card-bar-away" class="bg-danger h-full" style="width: 0%"></div>
                            </div>
                            <div class="text-[10px] text-ink-muted mono flex justify-between pt-1 border-t border-line/40">
                                <span>Incertitude (CI80) :</span>
                                <span id="card-ci80-away" class="text-ink">--</span>
                            </div>
                        </div>
                    </div>

                    <!-- Grille Marchés Dérivés & Top Scores -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <!-- Marchés Dérivés Mathématiques -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-line/60">
                                <span class="text-xs font-bold text-ink uppercase tracking-wider mono">Marchés Dérivés</span>
                                <span class="text-[10px] text-ink-muted mono">Dixon-Coles M3</span>
                            </div>

                            <div class="grid grid-cols-2 gap-2 text-xs">
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">Double Chance 1X</span>
                                    <strong id="market-dc-1x" class="text-success">--%</strong>
                                </div>
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">Double Chance X2</span>
                                    <strong id="market-dc-x2" class="text-danger">--%</strong>
                                </div>
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">+2.5 Buts</span>
                                    <strong id="market-over-25" class="text-bronze">--%</strong>
                                </div>
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">-2.5 Buts</span>
                                    <strong id="market-under-25" class="text-ink-muted">--%</strong>
                                </div>
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">Les 2 Marquent</span>
                                    <strong id="market-btts-yes" class="text-success">--%</strong>
                                </div>
                                <div class="p-2.5 rounded bg-canvas border border-line/50 flex justify-between items-center mono">
                                    <span class="text-ink-muted">12</span>
                                    <strong id="market-dc-12" class="text-ink">--%</strong>
                                </div>
                            </div>
                            <div id="modal-extra-markets" class="space-y-1 text-[11px] mono"></div>
                        </div>

                        <!-- Top 5 Scores Exacts les plus probables -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-line/60">
                                <span class="text-xs font-bold text-ink uppercase tracking-wider mono">Top Scores Probables</span>
                                <span class="text-[10px] text-ink-muted mono">Probabilité cumulée</span>
                            </div>

                            <div id="modal-top-scores-list" class="space-y-1.5 text-xs mono">
                                <!-- Injecté dynamiquement en JS -->
                            </div>
                        </div>
                    </div>

                    <!-- Heatmap Poisson (0 à 5 Buts) -->
                    <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-ink uppercase tracking-wider mono">Matrice Complète des Scores (0 à 5 buts)</span>
                            <span class="text-[10px] text-ink-muted mono">Lignes = Domicile · Colonnes = Extérieur</span>
                        </div>
                        <div class="overflow-x-auto">
                            <table id="modal-heatmap-table" class="border-collapse text-center mx-auto text-[11px] mono">
                                <!-- Généré dynamiquement en JS -->
                            </table>
                        </div>
                    </div>
                </div>

                <!-- ───────────────────────────────────────────────────────── -->
                <!-- ONGLET 3 : COTES RÉELLES & DÉVIGEAGE                      -->
                <!-- ───────────────────────────────────────────────────────── -->
                <div id="modal-tab-content-cotes" role="tabpanel" aria-labelledby="tab-btn-cotes" tabindex="0" class="space-y-4 hidden">
                    <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                        <div class="flex items-center justify-between pb-2.5 border-b border-line/60">
                            <div>
                                <h4 class="text-xs font-bold text-ink uppercase tracking-wider mono">Comparatif Cotes Marché vs Modèle</h4>
                                <p class="text-[11px] text-ink-muted">Cotes réelles enregistrées et détection mathématique de la valeur attendue (EV).</p>
                            </div>
                            <div id="modal-odds-overround" class="mono text-xs text-bronze">
                                Marge bookmaker : --
                            </div>
                        </div>

                        <!-- Tableau des Cotes -->
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs mono">
                                <thead class="bg-canvas text-ink-muted border-b border-line text-[11px]">
                                    <tr>
                                        <th class="py-2.5 px-3">Issue</th>
                                        <th class="py-2.5 px-3 text-center">Cote Bookmaker</th>
                                        <th class="py-2.5 px-3 text-center">Cote Juste Modèle</th>
                                        <th class="py-2.5 px-3 text-center">Valeur Attendue (EV)</th>
                                        <th class="py-2.5 px-3 text-right">Source / Date</th>
                                    </tr>
                                </thead>
                                <tbody id="modal-odds-table-body" class="divide-y divide-line">
                                    <!-- Injecté dynamiquement en JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- ───────────────────────────────────────────────────────── -->
                <!-- ONGLET 4 : FORME & CONFRONTATIONS DIRECTES               -->
                <!-- ───────────────────────────────────────────────────────── -->
                <div id="modal-tab-content-forme" role="tabpanel" aria-labelledby="tab-btn-forme" tabindex="0" class="space-y-4 hidden">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <!-- 5 Derniers Matchs Domicile -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-line/60">
                                <span id="modal-forme-home-title" class="text-xs font-bold text-ink">Forme Domicile</span>
                                <span id="modal-forme-home-badges" class="flex gap-1 mono text-[10px]"></span>
                            </div>
                            <div id="modal-forme-home-list" class="space-y-1.5 text-xs mono">
                                <!-- Injecté en JS -->
                            </div>
                        </div>

                        <!-- 5 Derniers Matchs Extérieur -->
                        <div class="p-4 rounded-lg bg-card border border-line space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-line/60">
                                <span id="modal-forme-away-title" class="text-xs font-bold text-ink">Forme Extérieur</span>
                                <span id="modal-forme-away-badges" class="flex gap-1 mono text-[10px]"></span>
                            </div>
                            <div id="modal-forme-away-list" class="space-y-1.5 text-xs mono">
                                <!-- Injecté en JS -->
                            </div>
                        </div>
                    </div>

                    <!-- Confrontations Directes (H2H) -->
                    <div class="p-4 rounded-lg bg-card border border-line space-y-2.5">
                        <div class="text-xs font-bold text-ink uppercase tracking-wider mono pb-1 border-b border-line/60">
                            Historique des Confrontations Directes
                        </div>
                        <div id="modal-h2h-list" class="space-y-1 text-xs mono">
                            <!-- Injecté en JS -->
                        </div>
                    </div>
                </div>

            </div>

        </div>
    </div>
</div>

<!-- Logique JavaScript Interactive du Modal -->
<script>
    let currentModalMatchId = null;
    let modalCloseTimer = null;
    let modalReturnFocus = null;

    function openMatchModal(matchId) {
        currentModalMatchId = matchId;
        const overlay = document.getElementById('match-modal-overlay');
        const spinner = document.getElementById('modal-loading-spinner');
        const body = document.getElementById('modal-body-content');

        // Annule une fermeture encore en cours d'animation.
        clearTimeout(modalCloseTimer);

        if (overlay.classList.contains('hidden')) {
            modalReturnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        }
        overlay.classList.remove('hidden');
        overlay.setAttribute('aria-hidden', 'false');
        document.getElementById('modal-close-btn').focus();
        // Deux frames : l'état de départ (opacité 0) est peint avant le fondu.
        requestAnimationFrame(() => requestAnimationFrame(() => overlay.classList.add('is-open')));
        document.body.style.overflow = 'hidden';

        spinner.classList.remove('hidden');
        body.classList.add('hidden');

        // Réinitialisation vers l'onglet Pronostic
        switchModalTab('pronostic');

        // Récupération des données complètes du match
        fetch(`/matches/${matchId}/modal-data`, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => res.json())
        .then(data => {
            renderModalData(data);
            spinner.classList.add('hidden');
            body.classList.remove('hidden');
        })
        .catch(err => {
            console.error('Erreur modal:', err);
            spinner.innerHTML = '<div class="text-xs text-danger mono">Impossible de charger les données du match.</div>';
        });
    }

    document.querySelectorAll('.modal-tab-btn').forEach((button, index, buttons) => {
        button.addEventListener('keydown', function(event) {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;

            event.preventDefault();
            const direction = event.key === 'ArrowRight' ? 1 : -1;
            const nextIndex = (index + direction + buttons.length) % buttons.length;
            const nextButton = buttons[nextIndex];
            switchModalTab(nextButton.id.replace('tab-btn-', ''));
            nextButton.focus();
        });
    });

    function closeMatchModal() {
        const overlay = document.getElementById('match-modal-overlay');
        if (!overlay || overlay.classList.contains('hidden')) return;

        // Fondu de fermeture, puis masquage (masquer tout de suite couperait l'animation).
        overlay.classList.remove('is-open');
        overlay.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        currentModalMatchId = null;
        if (modalReturnFocus?.isConnected) {
            modalReturnFocus.focus();
        }
        modalReturnFocus = null;
        clearTimeout(modalCloseTimer);
        modalCloseTimer = setTimeout(() => overlay.classList.add('hidden'), 220);
    }

    document.addEventListener('keydown', function(e) {
        const overlay = document.getElementById('match-modal-overlay');
        if (!overlay || overlay.classList.contains('hidden') || overlay.getAttribute('aria-hidden') === 'true') return;

        if (e.key === 'Escape') {
            e.preventDefault();
            closeMatchModal();
            return;
        }

        if (e.key !== 'Tab') return;

        const focusable = Array.from(overlay.querySelectorAll('a[href], button:not(:disabled), [tabindex]:not([tabindex="-1"])'))
            .filter(element => element.getClientRects().length > 0);
        if (focusable.length === 0) {
            e.preventDefault();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (!overlay.contains(document.activeElement) || (e.shiftKey && document.activeElement === first)) {
            e.preventDefault();
            (e.shiftKey ? last : first).focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
        }
    });

    // Fermeture en cliquant sur l'arrière-plan
    document.getElementById('match-modal-overlay').addEventListener('click', function(e) {
        if (e.target === this || e.target.firstElementChild === document.getElementById('match-modal-card')) {
            closeMatchModal();
        }
    });

    function switchModalTab(tabName) {
        const tabs = ['pronostic', 'cotes', 'forme'];
        tabs.forEach(t => {
            const btn = document.getElementById(`tab-btn-${t}`);
            const content = document.getElementById(`modal-tab-content-${t}`);
            if (btn && content) {
                btn.setAttribute('aria-selected', t === tabName ? 'true' : 'false');
                btn.tabIndex = t === tabName ? 0 : -1;
                if (t === tabName) {
                    btn.classList.add('border-bronze', 'text-bronze');
                    btn.classList.remove('border-transparent', 'text-ink-muted');
                    content.classList.remove('hidden');
                } else {
                    btn.classList.remove('border-bronze', 'text-bronze');
                    btn.classList.add('border-transparent', 'text-ink-muted');
                    content.classList.add('hidden');
                }
            }
        });
    }

    function unitProbability(value) {
        if (value === null || value === undefined || value === '') return null;
        const number = Number(value);
        if (!Number.isFinite(number) || number < 0 || number > 1) return null;
        return number;
    }

    function formatProbability(value) {
        return value === null ? '—' : Math.round(value * 100) + '%';
    }

    function formatAvailableNumber(value) {
        if (value === null || value === undefined || value === '') return '—';
        const number = Number(value);
        return Number.isFinite(number) ? String(number) : '—';
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (character) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        })[character]);
    }

    function formatRecordedScore(home, away) {
        const homeKnown = home !== null && home !== undefined && home !== '' && Number.isFinite(Number(home));
        const awayKnown = away !== null && away !== undefined && away !== '' && Number.isFinite(Number(away));
        return homeKnown && awayKnown ? `${Number(home)} - ${Number(away)}` : null;
    }

    function sumProbabilities(left, right) {
        return left === null || right === null ? null : left + right;
    }

    function renderProbabilityCard(side, probability) {
        document.getElementById('card-prob-' + side).innerText = formatProbability(probability);
        document.getElementById('card-fair-' + side).innerText = probability !== null && probability > 0
            ? '@' + (1 / probability).toFixed(2)
            : 'Non disponible';
        document.getElementById('card-bar-' + side).style.width = probability === null ? '0%' : (probability * 100) + '%';
    }

    function renderModalData(data) {
        const info = data.match_info;
        const pronostic = data.pronostic;
        const officialPrediction = data.official_prediction;
        const cotes = data.cotes;
        const forme = data.forme;

        // En-tête
        document.getElementById('modal-league-badge').innerText = info.league;
        document.getElementById('modal-match-date').innerText = info.match_date_douala;
        document.getElementById('modal-data-source').innerText = info.data_source;
        document.getElementById('modal-full-link').href = `/matches/${info.id}`;

        // Noms & Buts attendus
        document.getElementById('modal-title').innerText = `${info.home_team} contre ${info.away_team}`;
        document.getElementById('modal-home-name').innerText = info.home_team;
        document.getElementById('modal-away-name').innerText = info.away_team;
        document.getElementById('card-label-home').innerText = '1 · ' + info.home_short;
        document.getElementById('card-label-away').innerText = '2 · ' + info.away_short;

        document.getElementById('modal-home-xg').innerText = formatAvailableNumber(pronostic.expected_goals ? pronostic.expected_goals.home : null);
        document.getElementById('modal-away-xg').innerText = formatAvailableNumber(pronostic.expected_goals ? pronostic.expected_goals.away : null);

        const recordedScore = formatRecordedScore(info.home_score, info.away_score);

        // Score ou Statut
        if (info.status === 'FINISHED') {
            document.getElementById('modal-score-badge').innerText = recordedScore || 'Score indisponible';
            document.getElementById('modal-status-text').innerText = 'TERMINÉ';
            document.getElementById('modal-status-text').className = 'text-[10px] text-bronze mono mt-1 font-bold';
        } else if (info.status === 'IN_PLAY' || info.status === 'PAUSED' || info.status === 'LIVE') {
            document.getElementById('modal-score-badge').innerText = recordedScore || 'Score indisponible';
            document.getElementById('modal-status-text').innerText = 'EN DIRECT';
            document.getElementById('modal-status-text').className = 'text-[10px] text-success mono mt-1 font-bold animate-pulse';
        } else {
            document.getElementById('modal-score-badge').innerText = 'VS';
            document.getElementById('modal-status-text').innerText = 'PROGRAMMÉ · ' + info.match_time_douala;
            document.getElementById('modal-status-text').className = 'text-[10px] text-ink-muted mono mt-1 uppercase tracking-widest';
        }

        // Forme rapide sous le nom
        document.getElementById('modal-home-form').innerText = forme.home_form_string || 'Non mesurée';
        document.getElementById('modal-away-form').innerText = forme.away_form_string || 'Non mesurée';

        if (forme.home_elo) {
            document.getElementById('modal-home-elo-wrap').classList.remove('hidden');
            document.getElementById('modal-home-elo').innerText = forme.home_elo;
        } else {
            document.getElementById('modal-home-elo-wrap').classList.add('hidden');
        }

        if (forme.away_elo) {
            document.getElementById('modal-away-elo-wrap').classList.remove('hidden');
            document.getElementById('modal-away-elo').innerText = forme.away_elo;
        } else {
            document.getElementById('modal-away-elo-wrap').classList.add('hidden');
        }

        // ────────────────── TAB 1: PRONOSTIC ──────────────────
        const officialCard = document.getElementById('modal-official-pick');
        const officialSelection = document.getElementById('modal-official-selection');
        const officialDetail = document.getElementById('modal-official-detail');
        const officialMeta = document.getElementById('modal-official-meta');
        officialCard.classList.remove('hidden');
        officialSelection.textContent = '';
        officialDetail.textContent = '';
        officialMeta.textContent = '';
        if (!officialPrediction || !officialPrediction.is_official) {
            officialSelection.textContent = 'Aucun pronostic officiel publié pour ce match.';
            officialDetail.textContent = 'Les probabilités ci-dessous sont les sorties du modèle et ne constituent pas une sélection officielle enregistrée.';
        } else {
            const officialPick = officialPrediction.published_pick;
            const confidence = officialPrediction.confidence_tier ? `Fiabilité : ${officialPrediction.confidence_tier}` : '';
            const quality = Number.isFinite(Number(officialPrediction.quality_score)) ? ` · Données : ${Math.round(Number(officialPrediction.quality_score))}/100` : '';
            officialMeta.textContent = `${officialPrediction.model_version || 'Modèle Python'}${confidence ? ` · ${confidence}` : ''}${quality}`;
            if (officialPrediction.is_abstained) {
                officialSelection.textContent = 'Le modèle s’abstient : données insuffisantes pour publier une sélection.';
                officialDetail.textContent = 'Les probabilités indicatives restent visibles ci-dessous.';
            } else if (officialPick && officialPick.label) {
                officialSelection.textContent = officialPick.label;
                officialDetail.textContent = officialPick.probability !== null
                    ? `Probabilité du pronostic : ${formatProbability(unitProbability(officialPick.probability))}`
                    : 'Sélection publiée par le modèle Python.';
            } else {
                officialSelection.textContent = 'Pronostic officiel enregistré, sans sélection de marché publiée.';
                officialDetail.textContent = 'Consultez les probabilités 1N2 et les marchés calculés ci-dessous.';
            }
        }

        // Bouton « Ajouter au coupon » (module centralisé localStorage).
        const officialCouponSlot = document.getElementById('modal-official-coupon');
        if (officialCouponSlot) {
            officialCouponSlot.replaceChildren();
            const couponPick = officialPrediction && officialPrediction.is_official && !officialPrediction.is_abstained
                ? officialPrediction.published_pick
                : null;
            if (couponPick && couponPick.label && window.PronoCoupon) {
                const couponOdds = Number(couponPick.odds);
                window.PronoCoupon.attachButton(officialCouponSlot, {
                    matchId: info.id,
                    matchLabel: `${info.home_team} vs ${info.away_team}`,
                    league: info.league || '',
                    kickoff: info.match_time_douala ? `${info.match_time_douala} WAT` : '',
                    market: couponPick.market || 'Pronostic',
                    selection: couponPick.selection || 'published',
                    label: couponPick.label,
                    probability: unitProbability(couponPick.probability),
                    odds: Number.isFinite(couponOdds) && couponOdds > 1 ? couponOdds : null,
                });
            }
        }

        const probs = pronostic.probabilities || {};
        const pHome = unitProbability(probs.home ? probs.home.p : null);
        const pDraw = unitProbability(probs.draw ? probs.draw.p : null);
        const pAway = unitProbability(probs.away ? probs.away.p : null);

        renderProbabilityCard('home', pHome);
        renderProbabilityCard('draw', pDraw);
        renderProbabilityCard('away', pAway);

        if (probs.home && probs.home.ci80 && probs.home.ci80.length === 2) {
            document.getElementById('card-ci80-home').innerText = `${Math.round(probs.home.ci80[0]*100)}% – ${Math.round(probs.home.ci80[1]*100)}%`;
        } else {
            document.getElementById('card-ci80-home').innerText = 'Non estimable';
        }

        if (probs.draw && probs.draw.ci80 && probs.draw.ci80.length === 2) {
            document.getElementById('card-ci80-draw').innerText = `${Math.round(probs.draw.ci80[0]*100)}% – ${Math.round(probs.draw.ci80[1]*100)}%`;
        } else {
            document.getElementById('card-ci80-draw').innerText = 'Non estimable';
        }

        if (probs.away && probs.away.ci80 && probs.away.ci80.length === 2) {
            document.getElementById('card-ci80-away').innerText = `${Math.round(probs.away.ci80[0]*100)}% – ${Math.round(probs.away.ci80[1]*100)}%`;
        } else {
            document.getElementById('card-ci80-away').innerText = 'Non estimable';
        }

        // Marchés Dérivés
        const markets = pronostic.markets || {};
        const totals = markets.totals || {};
        const btts = markets.btts || {};

        const storedDoubleChance = markets.double_chance || {};
        document.getElementById('market-dc-1x').innerText = formatProbability(
            unitProbability(storedDoubleChance['1X']) ?? sumProbabilities(pHome, pDraw)
        );
        document.getElementById('market-dc-x2').innerText = formatProbability(
            unitProbability(storedDoubleChance['X2']) ?? sumProbabilities(pDraw, pAway)
        );
        document.getElementById('market-over-25').innerText = formatProbability(unitProbability(totals.over_2_5));
        document.getElementById('market-under-25').innerText = formatProbability(unitProbability(totals.under_2_5));
        document.getElementById('market-btts-yes').innerText = formatProbability(unitProbability(btts.yes));
        document.getElementById('market-dc-12').innerText = formatProbability(
            unitProbability(storedDoubleChance['12']) ?? sumProbabilities(pHome, pAway)
        );
        const extraMarkets = document.getElementById('modal-extra-markets');
        extraMarkets.replaceChildren();
        const extraLines = [];
        const pushLine = (label, value) => {
            const probability = unitProbability(value);
            if (probability === null) return;
            extraLines.push({ label, text: formatProbability(probability) });
        };
        pushLine('+0,5 but', totals.over_0_5);
        pushLine('+1,5 but', totals.over_1_5);
        pushLine('+3,5 buts', totals.over_3_5);
        pushLine('+4,5 buts', totals.over_4_5);
        const teamTotals = markets.team_totals || {};
        pushLine((info.home_short || 'Domicile') + ' +0,5', teamTotals.home && teamTotals.home.over_0_5);
        pushLine((info.home_short || 'Domicile') + ' +1,5', teamTotals.home && teamTotals.home.over_1_5);
        pushLine((info.away_short || 'Extérieur') + ' +0,5', teamTotals.away && teamTotals.away.over_0_5);
        pushLine((info.away_short || 'Extérieur') + ' +1,5', teamTotals.away && teamTotals.away.over_1_5);
        extraLines.slice(0, 6).forEach((line) => {
            const row = document.createElement('div');
            row.className = 'flex justify-between text-ink-muted';
            const name = document.createElement('span');
            name.textContent = line.label;
            const value = document.createElement('strong');
            value.className = 'text-ink';
            value.textContent = line.text;
            row.append(name, value);
            extraMarkets.append(row);
        });

        // Top Scores
        const topScoresList = document.getElementById('modal-top-scores-list');
        topScoresList.innerHTML = '';
        const topScores = Array.isArray(pronostic.top_scores) ? pronostic.top_scores : [];
        const recordedScores = topScores.filter((item) => item && item.score && unitProbability(item.p) !== null).slice(0, 5);
        if (recordedScores.length === 0) {
            topScoresList.innerHTML = '<div class="text-[11px] text-ink-muted p-2">Scores indisponibles</div>';
        }
        recordedScores.forEach((item, idx) => {
            const pPct = formatProbability(unitProbability(item.p));
            topScoresList.innerHTML += `
                <div class="flex items-center justify-between p-1.5 rounded bg-canvas border border-line/50">
                    <span class="flex items-center gap-2">
                        <span class="text-[10px] text-ink-muted">#${idx + 1}</span>
                        <strong class="text-ink">${escapeHtml(item.score)}</strong>
                    </span>
                    <span class="text-bronze font-bold">${pPct}</span>
                </div>
            `;
        });

        // Heatmap Matrix
        const heatmap = document.getElementById('modal-heatmap-table');
        heatmap.innerHTML = '';
        if (Array.isArray(data.score_matrix) && data.score_matrix.length > 0) {
            let html = '<thead><tr><th class="p-1 text-ink-muted text-[9px]">D \\ E</th>';
            for (let j = 0; j <= 5; j++) html += `<th class="p-1 text-ink-muted w-10">${j}</th>`;
            html += '</tr></thead><tbody>';
            for (let i = 0; i <= 5; i++) {
                html += `<tr><th class="p-1 text-ink-muted text-right pr-2">${i}</th>`;
                for (let j = 0; j <= 5; j++) {
                    const val = unitProbability(data.score_matrix[i] ? data.score_matrix[i][j] : null);
                    if (val === null) {
                        html += '<td class="p-0.5"><div class="w-10 h-8 rounded flex items-center justify-center text-[10px] border border-line text-ink-muted">—</div></td>';
                        continue;
                    }
                    const pct = Math.round(val * 100);
                    const opacity = Math.min(1.0, val / 0.12);
                    html += `
                        <td class="p-0.5">
                            <div class="w-10 h-8 rounded flex items-center justify-center text-[10px] border border-line"
                                 style="background-color: rgba(195, 161, 106, ${Math.max(0.08, opacity * 0.75)});"
                                 title="Score ${i}-${j} : ${(val * 100).toFixed(1)}%">
                                <span class="${opacity > 0.4 ? 'text-ink font-bold' : 'text-ink-muted'}">${pct}%</span>
                            </div>
                        </td>
                    `;
                }
                html += '</tr>';
            }
            html += '</tbody>';
            heatmap.innerHTML = html;
        } else {
            heatmap.innerHTML = '<tbody><tr><td class="p-3 text-xs text-ink-muted">Matrice indisponible</td></tr></tbody>';
        }

        // ────────────────── TAB 3: COTES RÉELLES ──────────────────
        const oddsTable = document.getElementById('modal-odds-table-body');
        oddsTable.innerHTML = '';

        if (cotes.has_odds && cotes.summary) {
            const overround = cotes.devig_analysis && Number.isFinite(Number(cotes.devig_analysis.overround))
                ? (Number(cotes.devig_analysis.overround) * 100).toFixed(2) + '%'
                : null;
            document.getElementById('modal-odds-overround').innerText = overround
                ? 'Marge bookmaker : ' + overround
                : 'Marge bookmaker : non calculée';

            const rows = [
                {label: 'Victoire ' + info.home_short, item: cotes.summary.home},
                {label: 'Match Nul', item: cotes.summary.draw},
                {label: 'Victoire ' + info.away_short, item: cotes.summary.away},
            ];

            rows.forEach(r => {
                if (r.item) {
                    const evKnown = Number.isFinite(Number(r.item.ev_pct));
                    const fairKnown = Number.isFinite(Number(r.item.fair_odds));
                    const evColor = evKnown && r.item.ev_pct > 0 ? 'text-success' : 'text-ink-muted';
                    const evSign = evKnown && r.item.ev_pct > 0 ? '+' : '';
                    oddsTable.innerHTML += `
                        <tr class="hover:bg-card">
                            <td class="py-2.5 px-3 font-bold text-ink">${escapeHtml(r.label)}</td>
                            <td class="py-2.5 px-3 text-center font-bold text-ink">${Number(r.item.bookmaker_odds).toFixed(2)}</td>
                            <td class="py-2.5 px-3 text-center text-success">${fairKnown ? Number(r.item.fair_odds).toFixed(2) : 'Non calculable'}</td>
                            <td class="py-2.5 px-3 text-center font-bold ${evColor}">${evKnown ? evSign + r.item.ev_pct + '%' : 'Non calculable'}</td>
                            <td class="py-2.5 px-3 text-right text-[10px] text-ink-muted">
                                <div>${escapeHtml(r.item.bookmaker)}</div>
                                <div class="text-[9px] text-ink-muted/70">${escapeHtml(r.item.updated_at || 'Récent')}</div>
                            </td>
                        </tr>
                    `;
                }
            });
        } else {
            document.getElementById('modal-odds-overround').innerText = 'Cotes fermées ou non enregistrées';
            oddsTable.innerHTML = `
                <tr>
                    <td colspan="5" class="py-6 text-center text-xs text-ink-muted">
                        Aucune cote bookmaker active enregistrée pour ce match. Les cotes fermées ou absentes ne sont pas inventées.
                    </td>
                </tr>
            `;
        }

        // ────────────────── TAB 4: FORME & CONFRONTATIONS ──────────────────
        document.getElementById('modal-forme-home-title').innerText = 'Forme ' + info.home_team;
        document.getElementById('modal-forme-away-title').innerText = 'Forme ' + info.away_team;

        const homeBadges = document.getElementById('modal-forme-home-badges');
        homeBadges.innerHTML = '';
        (forme.home_form_letters || []).forEach(l => {
            const cls = l === 'V' ? 'bg-success/20 text-success' : (l === 'D' ? 'bg-danger/20 text-danger' : 'bg-element text-ink-muted');
            homeBadges.innerHTML += `<span class="px-1.5 py-0.5 rounded ${cls}">${escapeHtml(l)}</span>`;
        });

        const awayBadges = document.getElementById('modal-forme-away-badges');
        awayBadges.innerHTML = '';
        (forme.away_form_letters || []).forEach(l => {
            const cls = l === 'V' ? 'bg-success/20 text-success' : (l === 'D' ? 'bg-danger/20 text-danger' : 'bg-element text-ink-muted');
            awayBadges.innerHTML += `<span class="px-1.5 py-0.5 rounded ${cls}">${escapeHtml(l)}</span>`;
        });

        const homeMatchesList = document.getElementById('modal-forme-home-list');
        homeMatchesList.innerHTML = '';
        if (forme.home_matches && forme.home_matches.length > 0) {
            forme.home_matches.forEach(m => {
                const cls = m.result === 'V' ? 'text-success' : (m.result === 'D' ? 'text-danger' : 'text-ink-muted');
                homeMatchesList.innerHTML += `
                    <div class="p-2 rounded bg-canvas border border-line/40 flex items-center justify-between">
                        <span><span class="text-ink-muted">${escapeHtml(m.date)}</span> vs ${escapeHtml(m.opponent)}</span>
                        <span class="font-bold ${cls}">${escapeHtml(m.score)} (${escapeHtml(m.result)})</span>
                    </div>
                `;
            });
        } else {
            homeMatchesList.innerHTML = '<div class="text-[11px] text-ink-muted p-2">Aucun match récent enregistré en base.</div>';
        }

        const awayMatchesList = document.getElementById('modal-forme-away-list');
        awayMatchesList.innerHTML = '';
        if (forme.away_matches && forme.away_matches.length > 0) {
            forme.away_matches.forEach(m => {
                const cls = m.result === 'V' ? 'text-success' : (m.result === 'D' ? 'text-danger' : 'text-ink-muted');
                awayMatchesList.innerHTML += `
                    <div class="p-2 rounded bg-canvas border border-line/40 flex items-center justify-between">
                        <span><span class="text-ink-muted">${escapeHtml(m.date)}</span> vs ${escapeHtml(m.opponent)}</span>
                        <span class="font-bold ${cls}">${escapeHtml(m.score)} (${escapeHtml(m.result)})</span>
                    </div>
                `;
            });
        } else {
            awayMatchesList.innerHTML = '<div class="text-[11px] text-ink-muted p-2">Aucun match récent enregistré en base.</div>';
        }

        const h2hList = document.getElementById('modal-h2h-list');
        h2hList.innerHTML = '';
        if (forme.h2h && forme.h2h.length > 0) {
            forme.h2h.forEach(h => {
                h2hList.innerHTML += `
                    <div class="p-1.5 rounded bg-canvas border border-line/40 flex justify-between">
                        <span class="text-ink-muted">${escapeHtml(h.date)}</span>
                        <span class="text-ink font-bold">${escapeHtml(h.score)}</span>
                    </div>
                `;
            });
        } else {
            h2hList.innerHTML = '<div class="text-[11px] text-ink-muted p-1">Aucune confrontation directe enregistrée dans la base actuelle.</div>';
        }
    }
</script>
