<x-app-layout>
    <div id="coupon-page" class="cp-page">
        <header class="cp-masthead">
            <div class="cp-masthead-copy">
                <p class="hm-kicker">Coupon personnel · Africa/Douala</p>
                <h1>Mon coupon <span class="cp-serif">vos sélections, en un seul endroit.</span></h1>
                <p class="cp-deck">Vos sélections enregistrées sur cet appareil. La cote cumulée est le produit des cotes bookmaker, jamais une probabilité.</p>
            </div>
            <aside class="cp-masthead-meta" aria-label="Accès rapide">
                <a href="{{ route('dashboard') }}" class="cp-back-link">Découvrir les pronostics <span aria-hidden="true">→</span></a>
            </aside>
        </header>

        <!-- État vide -->
        <section id="coupon-empty" hidden class="coupon-empty cp-empty">
            <div class="coupon-empty-icon" aria-hidden="true">
                <svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"></path>
                </svg>
            </div>
            <h2>Votre coupon est actuellement vide</h2>
            <p>Ajoutez des pronostics depuis le tableau de bord, la liste des matchs ou une analyse détaillée. Ils restent ici après une actualisation ou la fermeture du navigateur.</p>
            <a href="{{ route('dashboard') }}" class="cp-primary-link">Découvrir les pronostics <span aria-hidden="true">→</span></a>
        </section>

        <!-- Contenu du coupon -->
        <div id="coupon-content" hidden class="cp-content">
            <section class="coupon-summary cp-summary">
                <div class="coupon-summary-grid">
                    <div>
                        <span class="coupon-summary-label">Sélections</span>
                        <strong id="coupon-page-count" class="coupon-summary-value">0</strong>
                    </div>
                    <div class="coupon-summary-odds">
                        <span class="coupon-summary-label">Cote cumulée</span>
                        <strong id="coupon-cumulative" class="coupon-cumulative">—</strong>
                        <p id="coupon-cumulative-note" hidden class="coupon-cumulative-note" role="status"></p>
                        <p id="coupon-valid-count" hidden class="coupon-valid-count"></p>
                    </div>
                </div>
                <div class="cp-summary-actions">
                    <a href="{{ route('dashboard') }}" class="coupon-action-btn cp-action-btn">Ajouter d’autres pronostics</a>
                    <button type="button" data-coupon-clear-open class="coupon-action-btn is-danger cp-action-btn">Vider mon coupon</button>
                </div>
            </section>

            <section aria-label="Sélections du coupon" class="cp-list-section">
                <ul id="coupon-list" class="coupon-list"></ul>
            </section>

            <p class="cp-note">Une probabilité est une estimation du modèle, pas une cote. Aucune probabilité combinée n’est calculée : deux sélections d’un même match peuvent être corrélées. Vérifiez les cotes auprès du bookmaker avant toute décision.</p>
        </div>

    </div>

    @push('modals')
        <!-- Confirmation de suppression complète -->
        <div id="coupon-clear-dialog" hidden class="coupon-dialog" role="dialog" aria-modal="true" aria-labelledby="coupon-clear-title">
            <div class="coupon-dialog-card cp-dialog-card">
                <p class="hm-kicker">Confirmation</p>
                <h2 id="coupon-clear-title">Vider votre coupon ?</h2>
                <p class="cp-dialog-text">Toutes les sélections seront supprimées de cet appareil. Cette action ne peut pas être annulée.</p>
                <div class="cp-dialog-actions">
                    <button type="button" data-coupon-clear-cancel class="coupon-action-btn cp-action-btn">Annuler</button>
                    <button type="button" data-coupon-clear-confirm class="coupon-action-btn is-danger cp-action-btn">Confirmer la suppression</button>
                </div>
            </div>
        </div>
    @endpush
</x-app-layout>
