@props(['compact' => false])

@php
    $isActive = request()->routeIs('coupon.*');
@endphp

@if($compact)
    <a href="{{ route('coupon.index') }}" class="relative p-2 rounded border border-line bg-panel hover:border-bronze/60 text-ink-muted hover:text-ink transition-colors {{ $isActive ? 'border-bronze text-bronze' : '' }}" title="Mon coupon" aria-label="Mon coupon">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"></path>
        </svg>
        <span data-coupon-count class="coupon-nav-badge {{ $isActive ? 'is-active' : '' }}">0</span>
    </a>
@else
    <a href="{{ route('coupon.index') }}" class="flex items-center space-x-3 px-3 py-2.5 rounded-md text-sm font-medium transition-colors {{ $isActive ? 'bg-element text-bronze border border-line' : 'text-ink-muted hover:text-ink hover:bg-panel' }}">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 00-2 2v3a2 2 0 110 4v3a2 2 0 002 2h14a2 2 0 002-2v-3a2 2 0 110-4V7a2 2 0 00-2-2H5z"></path>
        </svg>
        <span class="flex-1">Mon coupon</span>
        <span data-coupon-count class="coupon-nav-badge {{ $isActive ? 'is-active' : '' }}">0</span>
    </a>
@endif
