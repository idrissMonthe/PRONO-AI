<x-app-layout>
    <div id="coupon-page" class="max-w-5xl mx-auto space-y-5">
        <header class="flex flex-wrap items-end justify-between gap-3 pb-3 border-b border-line">
            <div>
                <p class="mono text-xs uppercase tracking-[0.2em] text-bronze">Coupon personnel</p>
                <h1 class="mt-1 text-2xl sm:text-3xl font-extrabold tracking-tight text-ink">Mon coupon</h1>
                <p class="mt-1 text-xs sm:text-sm text-ink-muted">Tes sélections enregistrées sur cet appareil. La cote cumulée est le produit des cotes bookmaker, jamais une probabilité.</p>
            </div>
            <a href="{{ route('dashboard') }}" class="text-link text-sm">Découvrir les pronostics →</a>
        </header>

        <!-- État vide -->
        <section id="coupon-empty" hidden class="coupon-empty">
            <div class="coupon-empty-icon" aria-hidden="true">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"></path>
                </svg>
            </div>
            <h2 class="text-lg font-bold text-ink">Ton coupon est actuellement vide</h2>
            <p class="mt-1 text-sm text-ink-muted max-w-md mx-auto">Ajoute des pronostics depuis le tableau de bord, la liste des matchs ou une analyse détaillée. Ils restent ici même après une actualisation ou la fermeture du navigateur.</p>
            <a href="{{ route('dashboard') }}" class="primary-btn mt-4 inline-flex">Découvrir les pronostics <span>→</span></a>
        </section>

        <!-- Contenu du coupon -->
        <div id="coupon-content" hidden class="space-y-4">
            <section class="coupon-summary">
                <div class="coupon-summary-grid">
                    <div>
                        <span class="coupon-summary-label">Sélections</span>
                        <strong id="coupon-page-count" class="coupon-summary-value mono">0</strong>
                    </div>
                    <div class="coupon-summary-odds">
                        <span class="coupon-summary-label">Cote cumulée</span>
                        <strong id="coupon-cumulative" class="coupon-cumulative mono">—</strong>
                        <p id="coupon-cumulative-note" hidden class="coupon-cumulative-note" role="status"></p>
                        <p id="coupon-valid-count" hidden class="coupon-valid-count mono"></p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('dashboard') }}" class="coupon-action-btn">Ajouter d’autres pronostics</a>
                    <button type="button" data-coupon-clear-open class="coupon-action-btn is-danger">Vider mon coupon</button>
                </div>
            </section>

            <section aria-label="Sélections du coupon">
                <ul id="coupon-list" class="coupon-list"></ul>
            </section>

            <p class="text-[11px] leading-relaxed text-ink-muted">Une probabilité est une estimation du modèle, pas une cote. Aucune probabilité combinée n’est calculée : deux sélections d’un même match peuvent être corrélées. Vérifie les cotes auprès du bookmaker avant toute décision.</p>
        </div>

        <!-- Confirmation de suppression complète -->
        <div id="coupon-clear-dialog" hidden class="coupon-dialog" role="dialog" aria-modal="true" aria-labelledby="coupon-clear-title">
            <div class="coupon-dialog-card">
                <h2 id="coupon-clear-title" class="text-base font-bold text-ink">Vider ton coupon ?</h2>
                <p class="mt-1.5 text-sm text-ink-muted">Toutes les sélections seront supprimées de cet appareil. Cette action ne peut pas être annulée.</p>
                <div class="mt-4 flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                    <button type="button" data-coupon-clear-cancel class="coupon-action-btn">Annuler</button>
                    <button type="button" data-coupon-clear-confirm class="coupon-action-btn is-danger">Confirmer la suppression</button>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
