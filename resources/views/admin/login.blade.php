<x-app-layout>
    <div class="mx-auto max-w-md rounded-xl border border-line bg-card p-6 sm:p-8">
        <h1 class="text-xl font-bold text-ink">Accès administrateur</h1>
        <p class="mt-2 text-sm text-ink-muted">Connectez-vous pour modifier les données et les paramètres de la plateforme.</p>

        @if (! $passwordConfigured)
            <div class="mt-5 rounded border border-danger/40 bg-danger/10 p-3 text-sm text-danger">
                Les écritures sont verrouillées. Configurez <code>APP_ADMIN_PASSWORD</code> dans l’environnement de production.
            </div>
        @else
            <form method="POST" action="{{ route('admin.login.submit') }}" class="mt-6 space-y-4">
                @csrf
                <label for="admin-password" class="block text-xs font-semibold text-ink-muted">Mot de passe administrateur</label>
                <input id="admin-password" name="password" type="password" required autocomplete="current-password"
                       class="w-full rounded border border-line bg-canvas px-3 py-2.5 text-sm text-ink focus:border-bronze focus:outline-none">
                @error('password') <p class="text-xs text-danger">{{ $message }}</p> @enderror
                <button type="submit" class="w-full rounded bg-bronze px-4 py-2.5 text-sm font-bold text-canvas hover:bg-bronze-soft">Se connecter</button>
            </form>
        @endif
    </div>
</x-app-layout>
