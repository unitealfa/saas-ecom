<?php

it('shows the current price when no promotion is supplied', function (): void {
    $html = view('storefront.components.product-price', ['product' => ['price' => '100.00', 'currency' => 'DZD']])->render();
    expect($html)->toContain('100.00 DZD')->not->toContain('Promotion', '<del>');
});

it('shows a backend confirmed promotion and its valid reference price', function (): void {
    $product = ['price' => '80.00', 'currency' => 'DZD', 'promotion' => ['applied' => true, 'requires_code' => false,
        'promotional_price' => '80.00', 'old_price' => '100.00', 'discount_percentage' => '20.00']];
    $html = view('storefront.components.product-price', ['product' => $product, 'promotionStyle' => [
        'promotion_badge_format' => 'percentage', 'promotion_price_colour' => 'red',
    ]])->render();
    expect($html)->toContain('-20.00 %', '<del>100.00 DZD</del>', '80.00 DZD', 'text-red-700');
});

it('presents a code offer as conditional without changing the current price', function (): void {
    $product = ['price' => '100.00', 'currency' => 'DZD', 'promotion' => ['applied' => false, 'requires_code' => true,
        'promotional_price' => '80.00', 'old_price' => '100.00', 'label' => 'Offre', 'code' => 'ESSAI', 'conditions' => 'Deux articles']];
    $html = view('storefront.components.product-price', compact('product'))->render();
    expect($html)->toContain('100.00 DZD', 'Offre avec code promotionnel', '80.00 DZD', 'Code : ESSAI', 'Deux articles')->not->toContain('<del>');
});

it('does not show a conflicting or unsafe promotion as applied', function (): void {
    $product = ['price' => '100.00', 'currency' => 'DZD', 'promotion' => ['applied' => true, 'requires_code' => false,
        'promotional_price' => '80.00', 'old_price' => '100.00', 'label' => '<script>alert(1)</script>']];
    $html = view('storefront.components.product-price', compact('product'))->render();
    expect($html)->toContain('100.00 DZD')->not->toContain('<del>', '<script>', '80.00 DZD');
});
