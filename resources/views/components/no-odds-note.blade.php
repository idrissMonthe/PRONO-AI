@props(['scope' => 'combines'])

@php
    $message = $scope === 'montante'
        ? "Les matchs sans cote bookmaker récente (par exemple la Taça de Portugal) sont exclus de la Montante et des combinés à cote réelle. Leurs pronostics restent visibles, mais aucun prix n’est inventé et les critères ne sont pas assouplis."
        : "Les combinés à cote réelle excluent les matchs sans cote bookmaker récente (par exemple la Taça de Portugal). Leurs pronostics restent visibles, mais aucun prix n’est inventé et les critères ne sont pas assouplis.";
@endphp

<p role="note" {{ $attributes->merge(['class' => 'rounded-lg border border-bronze/40 bg-bronze/10 px-3 py-2 text-xs leading-relaxed text-ink-muted']) }}>
    {{ $message }}
</p>
