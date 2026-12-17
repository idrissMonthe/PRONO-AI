@props([
    'matchId',
    'matchLabel',
    'league' => '',
    'kickoff' => '',
    'market' => '',
    'selection' => '',
    'label' => '',
    'probability' => null,
    'odds' => null,
    'compact' => false,
])

@php
    $cleanOdds = is_numeric($odds) && (float) $odds > 1.0 && (float) $odds <= 1000
        ? round((float) $odds, 3)
        : null;
    $cleanProbability = is_numeric($probability) && (float) $probability > 0 && (float) $probability < 1
        ? (float) $probability
        : null;
    $payload = [
        'matchId' => $matchId,
        'matchLabel' => $matchLabel,
        'league' => (string) $league,
        'kickoff' => (string) $kickoff,
        'market' => (string) $market,
        'selection' => (string) $selection,
        'label' => (string) $label,
        'probability' => $cleanProbability,
        'odds' => $cleanOdds,
    ];
@endphp

<button
    type="button"
    data-add-to-coupon
    data-coupon-item="{{ json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) }}"
    {{ $attributes->merge([
        'class' => 'coupon-add-btn' . ($compact ? ' is-compact' : ''),
        'aria-label' => 'Ajouter au coupon : ' . ($label !== '' ? $label : $matchLabel),
    ]) }}
>Ajouter au coupon</button>
