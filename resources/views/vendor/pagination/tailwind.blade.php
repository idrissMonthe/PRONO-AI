@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}">

        <div class="flex gap-2 items-center justify-between sm:hidden">

            @if ($paginator->onFirstPage())
                <span class="inline-flex items-center px-4 py-2 text-sm font-medium text-ink-muted bg-card border border-line cursor-not-allowed leading-5 rounded-md">
                    {!! __('pagination.previous') !!}
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="inline-flex items-center px-4 py-2 text-sm font-medium text-ink bg-card border border-line leading-5 rounded-md hover:text-bronze hover:bg-panel focus:outline-none transition ease-in-out duration-150">
                    {!! __('pagination.previous') !!}
                </a>
            @endif

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="inline-flex items-center px-4 py-2 text-sm font-medium text-ink bg-card border border-line leading-5 rounded-md hover:text-bronze hover:bg-panel focus:outline-none transition ease-in-out duration-150">
                    {!! __('pagination.next') !!}
                </a>
            @else
                <span class="inline-flex items-center px-4 py-2 text-sm font-medium text-ink-muted bg-card border border-line cursor-not-allowed leading-5 rounded-md">
                    {!! __('pagination.next') !!}
                </span>
            @endif

        </div>

        <div class="hidden sm:flex-1 sm:flex sm:gap-2 sm:items-center sm:justify-between">

            <div>
                <p class="text-sm text-ink-muted leading-5">
                    {!! __('Showing') !!}
                    @if ($paginator->firstItem())
                        <span class="font-medium">{{ $paginator->firstItem() }}</span>
                        {!! __('to') !!}
                        <span class="font-medium">{{ $paginator->lastItem() }}</span>
                    @else
                        {{ $paginator->count() }}
                    @endif
                    {!! __('of') !!}
                    <span class="font-medium">{{ $paginator->total() }}</span>
                    {!! __('results') !!}
                </p>
            </div>

            <div>
                <span class="inline-flex gap-2 rtl:flex-row-reverse">

                    {{-- Précédent : libellé texte, la navigation ne dépend pas d'un numéro --}}
                    @if ($paginator->onFirstPage())
                        <span aria-disabled="true" aria-label="{{ __('pagination.previous') }}">
                            <span class="inline-flex items-center px-3 py-2 text-sm font-medium text-ink-muted bg-card border border-line cursor-not-allowed leading-5 rounded-md">
                                {!! __('pagination.previous') !!}
                            </span>
                        </span>
                    @else
                        <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="inline-flex items-center px-3 py-2 text-sm font-medium text-ink-muted bg-card border border-line leading-5 rounded-md hover:text-bronze hover:bg-panel focus:outline-none transition ease-in-out duration-150" aria-label="{{ __('pagination.previous') }}">
                            {!! __('pagination.previous') !!}
                        </a>
                    @endif

                    <span class="inline-flex rtl:flex-row-reverse shadow-sm rounded-md">

                        {{-- Pagination Elements --}}
                        @foreach ($elements as $element)
                            {{-- "Three Dots" Separator --}}
                            @if (is_string($element))
                                <span aria-disabled="true">
                                    <span class="inline-flex items-center px-4 py-2 -ml-px text-sm font-medium text-ink-muted bg-card border border-line cursor-default leading-5">{{ $element }}</span>
                                </span>
                            @endif

                            {{-- Array Of Links --}}
                            @if (is_array($element))
                                @foreach ($element as $page => $url)
                                    @if ($page == $paginator->currentPage())
                                        <span aria-current="page">
                                            <span class="inline-flex items-center px-4 py-2 -ml-px text-sm font-medium text-ink bg-element border border-line cursor-default leading-5">{{ $page }}</span>
                                        </span>
                                    @else
                                        <a href="{{ $url }}" class="inline-flex items-center px-4 py-2 -ml-px text-sm font-medium text-ink-muted bg-card border border-line leading-5 hover:text-bronze hover:bg-panel focus:outline-none transition ease-in-out duration-150" aria-label="{{ __('Go to page :page', ['page' => $page]) }}">
                                            {{ $page }}
                                        </a>
                                    @endif
                                @endforeach
                            @endif
                        @endforeach

                    </span>

                    {{-- Suivant : libellé texte --}}
                    @if ($paginator->hasMorePages())
                        <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="inline-flex items-center px-3 py-2 text-sm font-medium text-ink-muted bg-card border border-line leading-5 rounded-md hover:text-bronze hover:bg-panel focus:outline-none transition ease-in-out duration-150" aria-label="{{ __('pagination.next') }}">
                            {!! __('pagination.next') !!}
                        </a>
                    @else
                        <span aria-disabled="true" aria-label="{{ __('pagination.next') }}">
                            <span class="inline-flex items-center px-3 py-2 text-sm font-medium text-ink-muted bg-card border border-line cursor-not-allowed leading-5 rounded-md">
                                {!! __('pagination.next') !!}
                            </span>
                        </span>
                    @endif
                </span>
            </div>
        </div>
    </nav>
@endif
