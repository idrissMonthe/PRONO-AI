<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <script>
        // Applique le thème mémorisé avant le premier rendu (évite un flash).
        (function () {
            try {
                var stored = localStorage.getItem('pronoia-theme');
                var theme = (stored === 'dark' || stored === 'light')
                    ? stored
                    : (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                document.documentElement.classList.toggle('dark', theme === 'dark');
                document.documentElement.dataset.theme = theme;
            } catch (e) {}
        })();
    </script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <meta name="theme-color" content="#101820">
    <style>
        /* Opt-in aux transitions entre pages : doit être inline dans <head>.
           Depuis une feuille externe, Chrome ne le voit pas au pagereveal
           (bug 573866980) et abandonne la transition. */
        @media (prefers-reduced-motion: no-preference) {
            @view-transition { navigation: auto; }
        }
    </style>
    <title>{{ $title ?? 'PRONO IA' }} — Football Intelligence Lab</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @if(request()->routeIs('dashboard', 'matches.index', 'matches.show', 'results', 'montante.index', 'coupon-builder.index', 'coupon.index', 'settings.index', 'comparator.*', 'performance.*', 'odds.*', 'parlays.*'))
        <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700;800;900&family=Newsreader:opsz,wght@6..72,400;6..72,500;6..72,600&display=swap" rel="stylesheet">
    @endif
</head>
@php
    $bodyThemeClass = match (true) {
        request()->routeIs('dashboard') => 'matchday home-page',
        request()->routeIs('matches.index') => 'matchday matches-page',
        request()->routeIs('matches.show') => 'matchday match-show-page',
        request()->routeIs('results') => 'matchday results-page',
        request()->routeIs('montante.index') => 'matchday montante-page',
        request()->routeIs('coupon-builder.index') => 'matchday coupon-builder-page',
        request()->routeIs('coupon.*') => 'matchday coupon-page',
        request()->routeIs('settings.index') => 'matchday settings-page',
        request()->routeIs('comparator.*') => 'matchday comparator-page',
        request()->routeIs('performance.*') => 'matchday performance-page',
        request()->routeIs('odds.*') => 'matchday odds-page',
        request()->routeIs('parlays.*') => 'matchday parlays-page',
        default => '',
    };
    $mainThemeClass = match (true) {
        request()->routeIs('dashboard') => 'home-main',
        request()->routeIs('matches.index') => 'matches-main',
        request()->routeIs('results') => 'results-main',
        request()->routeIs('montante.index') => 'montante-main',
        request()->routeIs('coupon-builder.index') => 'coupon-builder-main',
        request()->routeIs('coupon.*') => 'coupon-main',
        request()->routeIs('settings.index') => 'settings-main',
        request()->routeIs('matches.show', 'comparator.*', 'performance.*', 'odds.*', 'parlays.*') => 'lab-main',
        default => 'space-y-5',
    };
    $homeNavRoutes = ['dashboard', 'matches.index', 'matches.show', 'results', 'montante.index', 'coupon-builder.index', 'coupon.index', 'settings.index', 'comparator.index', 'performance.index', 'odds.index', 'parlays.index', 'parlays.show'];
@endphp
<body class="bg-canvas text-ink min-h-screen flex flex-col font-sans antialiased selection:bg-bronze/30 selection:text-ink overflow-x-hidden {{ $bodyThemeClass }}">

    <!-- Halo décoratif qui suit le curseur (masqué si mouvement réduit). -->
    <div id="cursor-spotlight" aria-hidden="true"></div>

    <!-- En-tête Global (CDC Section 4.1) -->
    <header class="site-header border-b border-line bg-card sticky top-0 z-30 px-4 sm:px-6 py-2.5 flex items-center justify-between">
        <div class="flex items-center space-x-3">
            <!-- Bouton Hamburger Mobile (< lg) -->
            <button id="mobile-menu-toggle" type="button" class="lg:hidden p-2 rounded-md border border-line bg-panel hover:border-bronze text-ink-muted hover:text-ink transition-colors focus:outline-none" aria-label="Ouvrir le menu" aria-controls="mobile-drawer" aria-expanded="false">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                </svg>
            </button>

            <a href="{{ route('dashboard') }}" class="brand-lockup flex items-center space-x-3 group">
                <div class="brand-seal w-8 h-8 rounded bg-bronze/15 border border-bronze/40 flex items-center justify-center text-bronze font-bold tracking-wider mono text-sm shrink-0">
                    Ω
                </div>
                <div>
                    <div class="brand-name text-base font-extrabold tracking-tight text-ink flex items-center gap-1.5 sm:gap-2">
                        <span>Prono<span class="brand-ia">IA</span></span>
                    </div>
                </div>
            </a>
        </div>

        <div class="flex items-center space-x-3 text-xs">
            <div class="header-date hidden sm:block text-ink-muted mono">
                <span>{{ now('Africa/Douala')->translatedFormat('d M Y') }}</span>
            </div>

            <x-coupon-nav-link compact />

            <button id="theme-toggle" type="button" class="p-2 rounded border border-line bg-panel hover:border-bronze/60 text-ink-muted hover:text-ink transition-colors" title="Changer de thème" aria-label="Changer de thème clair / sombre" aria-pressed="false">
                <svg class="w-4 h-4 theme-icon-sun" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                <svg class="w-4 h-4 theme-icon-moon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"></path></svg>
            </button>

            <a href="{{ route('settings.index') }}" class="p-2 rounded border border-line bg-panel hover:border-bronze/60 text-ink-muted hover:text-ink transition-colors" title="Réglages">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
            </a>
            @unless(app()->environment('local', 'testing'))
                @if(session()->get('admin_authenticated') === true)
                    <form method="POST" action="{{ route('admin.logout') }}">
                        @csrf
                        <button type="submit" class="rounded border border-line px-2.5 py-2 text-[11px] text-ink-muted hover:text-ink">Déconnexion</button>
                    </form>
                @else
                    <a href="{{ route('admin.login') }}" class="rounded border border-line px-2.5 py-2 text-[11px] text-bronze hover:border-bronze">Admin</a>
                @endif
            @endunless
        </div>
    </header>

    <!-- Tiroir Mobile (Drawer) pour écrans < lg -->
    <div id="mobile-drawer-backdrop" aria-hidden="true" class="fixed inset-0 bg-black/75 backdrop-blur-sm z-40 hidden transition-opacity duration-300 opacity-0 lg:hidden"></div>

    <aside id="mobile-drawer" aria-hidden="true" inert class="fixed inset-y-0 left-0 w-72 max-w-[85vw] bg-card border-r border-line z-50 flex flex-col justify-between p-4 shadow-2xl -translate-x-full transition-transform duration-300 ease-in-out lg:hidden">
        <div>
            <!-- Header du tiroir -->
            <div class="flex items-center justify-between pb-3 mb-3 border-b border-line">
                <div class="flex items-center space-x-2">
                    <div class="drawer-seal w-7 h-7 rounded bg-bronze/15 border border-bronze/40 flex items-center justify-center text-bronze font-bold mono text-xs">
                        Ω
                    </div>
                    <span class="drawer-title font-extrabold text-sm text-ink">Navigation</span>
                </div>
                <button id="mobile-drawer-close" type="button" class="p-1.5 rounded-md text-ink-muted hover:text-ink hover:bg-panel transition-colors" aria-label="Fermer le menu">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <!-- Liens de navigation mobile -->
            <nav aria-label="Navigation principale" class="space-y-1">
                <a href="{{ route('dashboard') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('dashboard') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path></svg>
                    <span>Aujourd'hui</span>
                </a>

                <a href="{{ route('matches.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('matches.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    <span>Matchs</span>
                </a>

                <a href="{{ route('results') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('results') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">✓</span><span>Résultats</span>
                </a>

                <a href="{{ route('montante.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('montante.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">↗</span><span>Montante</span>
                </a>

                <a href="{{ route('coupon-builder.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('coupon-builder.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">＋</span><span>Créer un coupon</span>
                </a>

                <x-coupon-nav-link />

                <a href="{{ route('comparator.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('comparator.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                    <span>Comparateur</span>
                </a>

                <a href="{{ route('odds.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('odds.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span>Cotes & Suivi</span>
                </a>

                <a href="{{ route('parlays.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('parlays.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"></path></svg>
                    <span class="flex items-center gap-1.5">
                        <span>Combinés</span>
                        <span class="w-1.5 h-1.5 rounded-full bg-bronze"></span>
                    </span>
                </a>

                <a href="{{ route('settings.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('settings.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                    <span>Paramètres & API</span>
                </a>
            </nav>
        </div>

        <!-- Mode & Éthique Notice (Mobile) -->
        <div class="drawer-notice p-3 rounded bg-panel border border-line text-[11px] text-ink-muted space-y-1.5 mt-4">
            <div class="flex items-center justify-between font-semibold text-ink">
                <span>Cadre Analytique</span>
                <span class="text-[9px] px-1.5 py-0.5 rounded bg-success/20 text-success">SANS ENJEU</span>
            </div>
            <p class="leading-relaxed">
                Outil personnel de modélisation mathématique. Aucun placement de pari d'argent.
            </p>
        </div>
    </aside>

    <div class="relative z-10 flex flex-1 min-w-0">
        <!-- Navigation Latérale Bureau (CDC Section 3.7) -->
        <aside class="site-nav hidden lg:flex w-56 border-r border-line bg-card flex-col p-3 shrink-0 {{ request()->routeIs($homeNavRoutes) ? 'home-nav' : '' }}">
            <nav class="space-y-1">
                <a href="{{ route('dashboard') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('dashboard') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path></svg>
                    <span>Aujourd'hui</span>
                </a>

                <a href="{{ route('matches.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('matches.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    <span>Matchs</span>
                </a>

                <a href="{{ route('results') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('results') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">✓</span><span>Résultats</span>
                </a>

                <a href="{{ route('montante.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('montante.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">↗</span><span>Montante</span>
                </a>

                <a href="{{ route('coupon-builder.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('coupon-builder.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <span class="w-4 text-center">＋</span><span>Créer un coupon</span>
                </a>

                <x-coupon-nav-link />

                <a href="{{ route('comparator.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('comparator.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                    <span>Comparateur</span>
                </a>

                <a href="{{ route('odds.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('odds.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span>Cotes & Suivi</span>
                </a>

                <a href="{{ route('parlays.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('parlays.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"></path></svg>
                    <span class="flex items-center gap-1.5">
                        <span>Combinés</span>
                        <span class="w-1.5 h-1.5 rounded-full bg-bronze"></span>
                    </span>
                </a>

                <a href="{{ route('settings.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ request()->routeIs('settings.*') ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                    <span>Paramètres & API</span>
                </a>
            </nav>

        </aside>

        <!-- Zone de Contenu Principal (min-w-0 évite les débordements flex) -->
        <main class="flex-1 min-w-0 overflow-y-auto p-4 sm:p-5 lg:p-6 {{ $mainThemeClass }}">
            @if(session('success'))
                <div class="p-4 rounded-md bg-success/15 border border-success/40 text-success text-sm flex items-center justify-between">
                    <span>{{ session('success') }}</span>
                </div>
            @endif

            @if(session('error'))
                <div class="p-4 rounded-md bg-danger/15 border border-danger/40 text-danger text-sm flex items-center justify-between">
                    <span>{{ session('error') }}</span>
                </div>
            @endif

            {{ $slot }}
        </main>
    </div>

    {{-- Modales : rendues hors de la zone de contenu pour couvrir tout l'écran --}}
    @stack('modals')

    <!-- Bannière Éthique & Jeu Responsable Obligatoire (CDC 28.2) -->
    <footer class="site-footer relative z-10 border-t border-line bg-card px-4 sm:px-6 py-2.5 text-[10px] text-ink-muted flex items-center justify-center sm:justify-between gap-2 text-center sm:text-left">
        <div class="flex flex-col sm:flex-row items-center sm:space-x-2 gap-1">
            <span class="text-bronze font-semibold shrink-0">Note :</span>
            <span>Les probabilités ne sont pas des certitudes; aucune mise réelle n’est effectuée.</span>
        </div>
        <a href="{{ route('settings.index') }}" class="hidden sm:inline mono text-ink-muted/70 hover:text-ink">Diagnostic</a>
    </footer>

    <!-- Remontée rapide sur les pages longues -->
    <button id="back-to-top" type="button" aria-label="Remonter en haut de la page" title="Remonter en haut"
        class="fixed bottom-5 right-5 z-40 inline-flex h-10 w-10 items-center justify-center rounded-full border border-line bg-card/90 text-ink-muted shadow-lg backdrop-blur hover:text-bronze hover:border-bronze">
        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"></path>
        </svg>
    </button>

    <!-- Script de gestion du tiroir mobile -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const toggleBtn = document.getElementById('mobile-menu-toggle');
            const closeBtn = document.getElementById('mobile-drawer-close');
            const drawer = document.getElementById('mobile-drawer');
            const backdrop = document.getElementById('mobile-drawer-backdrop');
            let drawerCloseTimer = null;

            function openDrawer() {
                if (!toggleBtn || !drawer || !backdrop) return;

                clearTimeout(drawerCloseTimer);
                drawer.inert = false;
                drawer.setAttribute('aria-hidden', 'false');
                toggleBtn.setAttribute('aria-expanded', 'true');
                toggleBtn.setAttribute('aria-label', 'Fermer le menu');
                backdrop.classList.remove('hidden');
                requestAnimationFrame(() => {
                    backdrop.classList.remove('opacity-0');
                    backdrop.classList.add('opacity-100');
                    drawer.classList.remove('-translate-x-full');
                    drawer.classList.add('translate-x-0');
                });
                document.body.classList.add('overflow-hidden');
                closeBtn?.focus();
            }

            function closeDrawer() {
                if (!toggleBtn || !drawer || !backdrop || toggleBtn.getAttribute('aria-expanded') !== 'true') return;

                clearTimeout(drawerCloseTimer);
                drawer.inert = true;
                drawer.setAttribute('aria-hidden', 'true');
                toggleBtn.setAttribute('aria-expanded', 'false');
                toggleBtn.setAttribute('aria-label', 'Ouvrir le menu');
                backdrop.classList.remove('opacity-100');
                backdrop.classList.add('opacity-0');
                drawer.classList.remove('translate-x-0');
                drawer.classList.add('-translate-x-full');
                drawerCloseTimer = setTimeout(() => {
                    backdrop.classList.add('hidden');
                    document.body.classList.remove('overflow-hidden');
                }, 300);
                const focusTarget = window.matchMedia('(max-width: 1023px)').matches
                    ? toggleBtn
                    : document.querySelector('.brand-lockup');
                focusTarget?.focus();
            }

            if (toggleBtn) toggleBtn.addEventListener('click', openDrawer);
            if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
            if (backdrop) backdrop.addEventListener('click', closeDrawer);

            document.addEventListener('keydown', function(event) {
                if (!drawer || toggleBtn?.getAttribute('aria-expanded') !== 'true') return;

                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeDrawer();
                    return;
                }

                if (event.key !== 'Tab') return;

                const focusable = Array.from(drawer.querySelectorAll('a[href], button:not(:disabled), [tabindex]:not([tabindex="-1"])'));
                if (focusable.length === 0) {
                    event.preventDefault();
                    return;
                }

                const first = focusable[0];
                const last = focusable[focusable.length - 1];
                if (!drawer.contains(document.activeElement) || (event.shiftKey && document.activeElement === first)) {
                    event.preventDefault();
                    (event.shiftKey ? last : first).focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            });

            // Bascule clair / sombre instantanée, mémorisée et sans rechargement.
            const root = document.documentElement;
            const themeBtn = document.getElementById('theme-toggle');

            function syncThemeButton() {
                if (!themeBtn) return;
                const isDark = root.classList.contains('dark');
                themeBtn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
                themeBtn.setAttribute('title', isDark ? 'Passer au thème clair' : 'Passer au thème sombre');
            }

            function applyTheme(theme) {
                root.classList.toggle('dark', theme === 'dark');
                root.dataset.theme = theme;
                try { localStorage.setItem('pronoia-theme', theme); } catch (e) {}
                syncThemeButton();
            }

            if (themeBtn) {
                themeBtn.addEventListener('click', function() {
                    applyTheme(root.classList.contains('dark') ? 'light' : 'dark');
                });
            }
            syncThemeButton();

            // Enfoncement au clic : une animation additive (Web Animations API)
            // ne redéclare aucune transition CSS, donc les utilitaires Tailwind
            // (transition-colors, duration-300, transition-transform du tiroir)
            // gardent la main. Un seul enfoncement : le contrôle le plus proche.
            const PRESSABLE = 'a[href], button, summary, [role="button"], label[for], [onclick]';
            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
            const pressAnimations = new WeakMap();
            const pressed = new Set();

            function releasePress(target) {
                const animation = pressAnimations.get(target);
                if (!animation) return;
                pressAnimations.delete(target);
                pressed.delete(target);
                // Remonte en douceur depuis la position courante (même clic bref).
                animation.reverse();
                animation.finished.then(() => animation.cancel()).catch(() => {});
            }

            // Relâchement manqué (fenêtre quittée, onglet masqué) : on ne doit
            // jamais laisser un élément enfoncé.
            function releaseAllPresses() {
                [...pressed].forEach(releasePress);
            }

            window.addEventListener('blur', releaseAllPresses);
            document.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'hidden') releaseAllPresses();
            });

            document.addEventListener('pointerdown', function(event) {
                if (event.button !== 0 || reducedMotion.matches) return;
                const target = event.target.closest(PRESSABLE);
                if (!target || target.matches(':disabled')) return;
                pressAnimations.get(target)?.cancel();
                pressed.add(target);
                pressAnimations.set(target, target.animate(
                    [{ transform: 'scale(1)' }, { transform: 'scale(.985)' }],
                    {
                        duration: 90,
                        easing: 'cubic-bezier(.22, .61, .36, 1)',
                        // S'ajoute au transform existant (survol) au lieu de le remplacer.
                        composite: 'add',
                        fill: 'both'
                    }
                ));
            }, { passive: true });

            ['pointerup', 'pointercancel'].forEach(function(type) {
                document.addEventListener(type, function(event) {
                    if (event.button !== 0) return;
                    const target = event.target.closest(PRESSABLE);
                    if (target) releasePress(target);
                }, { passive: true });
            });

            // Fermer si redimensionnement vers desktop
            window.addEventListener('resize', function() {
                if (window.innerWidth >= 1024) {
                    closeDrawer();
                }
            });
        });
    </script>
</body>
</html>
