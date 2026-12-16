@php
    $promotion = $pricedVariant['promotion'] ?? null;
    $percentage = $promotion['discount_percentage'] ?? null;
    $percentageLabel = $percentage !== null ? rtrim(rtrim($percentage, '0'), '.') : null;
@endphp
<div data-public-price class="space-y-2">
    <div class="flex flex-wrap items-baseline gap-3">
        <strong class="text-2xl font-semibold" data-price>{{ $pricedVariant['price'] }} {{ $currency }}</strong>
        <del class="text-sm text-zinc-500" data-old-price @if ($promotion === null) hidden @endif>{{ $pricedVariant['base_price'] }} {{ $currency }}</del>
    </div>
    <div data-promotion-box @if ($promotion === null) hidden @endif>
        <div class="flex flex-wrap items-center gap-2">
            <span data-promotion-badge class="rounded-full bg-red-100 px-3 py-1 text-sm font-semibold text-red-800">{{ $percentageLabel !== null ? '-'.$percentageLabel.' %' : 'Promotion' }}</span>
            <span data-promotion-label class="text-sm font-medium break-words">{{ $promotion['label'] ?? '' }}</span>
        </div>
        <p class="mt-1 text-sm font-medium text-red-700" data-promotion-saving>@if ($promotion !== null)Économisez {{ $promotion['discount_amount'] }} {{ $currency }} par unité@endif</p>
    </div>
</div>
