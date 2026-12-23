<x-app-layout title="Page introuvable">
    <div class="min-h-[60vh] flex items-center justify-center">
        <div class="w-full max-w-xl p-6 sm:p-8 rounded-xl border border-line bg-card text-center space-y-4">
            <span class="eyebrow">Erreur 404</span>
            <div class="text-5xl sm:text-6xl font-extrabold mono text-bronze leading-none">404</div>
            <h1 class="text-xl sm:text-2xl font-extrabold text-ink tracking-tight">Cette page n’existe pas</h1>
            <p class="text-sm text-ink-muted leading-relaxed">
                L’adresse demandée n’a pas été trouvée. Vérifiez le lien ou revenez aux pronostics disponibles.
            </p>
            <div class="flex flex-col sm:flex-row items-center justify-center gap-2 pt-1">
                <a href="{{ route('dashboard') }}" class="primary-btn w-full sm:w-auto">Retour à l’accueil</a>
                <a href="{{ route('matches.index') }}" class="secondary-btn w-full sm:w-auto">Voir les matchs</a>
            </div>
        </div>
    </div>
</x-app-layout>
