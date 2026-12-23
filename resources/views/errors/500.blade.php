<x-app-layout title="Erreur interne">
    <div class="min-h-[60vh] flex items-center justify-center">
        <div class="w-full max-w-xl p-6 sm:p-8 rounded-xl border border-line bg-card text-center space-y-4">
            <span class="eyebrow">Erreur 500</span>
            <div class="text-5xl sm:text-6xl font-extrabold mono text-danger leading-none">500</div>
            <h1 class="text-xl sm:text-2xl font-extrabold text-ink tracking-tight">Une erreur est survenue</h1>
            <p class="text-sm text-ink-muted leading-relaxed">
                Le serveur n’a pas pu traiter la demande. Réessayez dans un instant ; si le problème persiste, consultez les réglages de diagnostic.
            </p>
            <div class="flex flex-col sm:flex-row items-center justify-center gap-2 pt-1">
                <a href="{{ route('dashboard') }}" class="primary-btn w-full sm:w-auto">Retour à l’accueil</a>
                <a href="{{ route('settings.index') }}" class="secondary-btn w-full sm:w-auto">Ouvrir les réglages</a>
            </div>
        </div>
    </div>
</x-app-layout>
