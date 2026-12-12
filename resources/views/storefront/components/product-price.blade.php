@php
    $promotion = is_array($product['promotion'] ?? null) ? $product['promotion'] : [];
    $promotionStyle = $promotionStyle ?? [];
    $money = static fn ($value) => is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?\z/', $value) === 1;
    $shortText = static fn ($value, $limit) => is_string($value) && trim($value) !== '' && mb_strlen($value) <= $limit;
    $price = $product['price'] ?? null;
    $candidate = $promotion['promotional_price'] ?? null;
    $requiresCode = ($promotion['requires_code'] ?? null) === true;
    $validFlags = is_bool($promotion['requires_code'] ?? null) && is_bool($promotion['applied'] ?? null);
    $validPrice = $money($price) && $money($candidate);
    $applied = $validFlags && $validPrice && ! $requiresCode && $promotion['applied']
        && \Brick\Math\BigDecimal::of($price)->isEqualTo($candidate);
    $conditional = $validFlags && $validPrice && ! $applied
        && ($requiresCode || (! $promotion['applied'] && $shortText($promotion['conditions'] ?? null, 500)));
    $oldPrice = $promotion['old_price'] ?? $promotion['normal_price'] ?? null;
    $validOldPrice = $applied && $money($oldPrice) && \Brick\Math\BigDecimal::of($oldPrice)->isGreaterThan($price);
    $format = $promotionStyle['promotion_badge_format'] ?? 'label';
    $percentage = $promotion['discount_percentage'] ?? null;
    $amount = $promotion['discount_amount'] ?? null;
    $badge = match (true) {
        $format === 'percentage' && is_string($percentage) && preg_match('/\A(?:100(?:\.0{1,2})?|(?:[0-9]|[1-9][0-9])(?:\.[0-9]{1,2})?)\z/', $percentage) === 1 && preg_match('/[1-9]/', $percentage) === 1 => '-'.$percentage.' %',
        $format === 'amount' && $money($amount) && preg_match('/[1-9]/', $amount) === 1 => '-'.$amount.' '.($product['currency'] ?? ''),
        $format === 'label' && $shortText($promotion['label'] ?? null, 120) => $promotion['label'],
        default => null,
    };
    $badgeColour = ['red' => 'bg-red-100 text-red-800', 'blue' => 'bg-blue-100 text-blue-800', 'neutral' => 'bg-zinc-100 text-zinc-800'][$promotionStyle['promotion_badge_colour'] ?? 'red'] ?? 'bg-red-100 text-red-800';
    $badgePosition = ['before' => 'order-first', 'after' => 'order-last'][$promotionStyle['promotion_badge_position'] ?? 'before'] ?? 'order-first';
    $reducedColour = ['default' => '', 'red' => 'text-red-700', 'green' => 'text-green-700'][$promotionStyle['promotion_price_colour'] ?? 'default'] ?? '';
@endphp
@if (isset($price))
    <div class="flex flex-col items-start gap-1">
        @if (($applied || $conditional) && $badge !== null)<span class="{{ $badgeColour }} {{ $badgePosition }} rounded px-2 py-1 text-sm">{{ $badge }}</span>@endif
        @if ($validOldPrice && ($promotionStyle['promotion_old_price'] ?? 'strike') === 'strike')<p><del>{{ $oldPrice }} {{ $product['currency'] ?? '' }}</del></p>@endif
        <p class="{{ $priceClass ?? '' }} {{ $applied ? $reducedColour : '' }}">{{ ! empty($product['multiple_prices']) ? 'À partir de ' : '' }}{{ $price }} {{ $product['currency'] ?? '' }}</p>
        @if ($conditional)
            <p>{{ $requiresCode ? 'Offre avec code promotionnel' : 'Offre conditionnelle' }} : {{ $candidate }} {{ $product['currency'] ?? '' }}</p>
        @endif
        @if (($applied || $conditional) && ($promotionStyle['promotion_show_conditions'] ?? true) === true && $shortText($promotion['conditions'] ?? null, 500))<p>{{ $promotion['conditions'] }}</p>@endif
        @if ($conditional && $requiresCode && ($promotionStyle['promotion_show_code'] ?? true) === true && $shortText($promotion['code'] ?? null, 64))<p>Code : {{ $promotion['code'] }}</p>@endif
    </div>
@endif
