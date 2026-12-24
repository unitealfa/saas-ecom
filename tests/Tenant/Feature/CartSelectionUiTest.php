<?php

use App\Services\Tenant\Storefront\LandingOrderLayout;

test('custom landing layouts expose cart controls only outside preview', function (): void {
    $form = ['product_uuid' => '123e4567-e89b-12d3-a456-426614174000',
        'max_lines' => 20, 'max_quantity' => 2147483647,
        'geography' => ['provinces' => [], 'municipalities' => []],
        'product' => ['currency' => 'DZD', 'quote_url' => '/prix', 'options' => [],
            'allows_customization' => false, 'variants' => [['uuid' => '123e4567-e89b-12d3-a456-426614174001',
                'label' => 'Standard', 'price' => '100.00', 'base_price' => '100.00', 'promotion' => null,
                'available_stock' => 5, 'option_values' => []]]]];
    $layout = app(LandingOrderLayout::class);
    foreach ([true, false] as $enabled) {
        $official = view('storefront.components.order-preparation', [
            'orderForm' => $form, 'landingPage' => true, 'cartEnabled' => $enabled,
        ])->render();
        $html = $layout->render(LandingOrderLayout::exampleHtml(), $official);
        expect($html)->toContain('data-cart-view')->not->toContain('data-contact-fields');
        if ($enabled) {
            expect($html)->toContain('data-cart-add', 'data-cart-message');
        } else {
            expect($html)->not->toContain('data-cart-add');
        }
    }
});
