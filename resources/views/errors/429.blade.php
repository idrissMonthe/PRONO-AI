<x-app-layout title="Trop de requêtes">
    <div class="min-h-[60vh] flex items-center justify-center">
        <div class="w-full max-w-xl p-6 sm:p-8 rounded-xl border border-line bg-card text-center space-y-4">
            <span class="eyebrow">Erreur 429</span>
            <div class="text-5xl sm:text-6xl font-extrabold mono text-danger leading-none">429</div>
            <h1 class="text-xl sm:text-2xl font-extrabold text-ink tracking-tight">Trop de requêtes</h1>
            <p class="text-sm text-ink-muted leading-relaxed">
                Trop d’essais en peu de temps. Patientez un instant, puis réessayez.
            </p>
            <div class="flex flex-col sm:flex-row items-center justify-center gap-2 pt-1">
                <button type="button" onclick="window.location.reload()" class="primary-btn w-full sm:w-auto">Réessayer</button>
                <a href="{{ route('dashboard') }}" class="secondary-btn w-full sm:w-auto">Retour à l’accueil</a>
            </div>
        </div>
    </div>
</x-app-layout>
