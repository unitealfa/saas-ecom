<?php

use App\Services\Tenant\Storefront\TemplateRegistry;

test('each enabled storefront header exposes exactly one guest cart link', function (): void {
    $headers = app(TemplateRegistry::class)->forFamily('header');

    expect($headers)->not->toBeEmpty();

    foreach ($headers as $header) {
        $html = view($header['view'], [
            'template' => $header,
            'data' => ['profile' => ['shop_name' => 'Boutique test'], 'categories' => []],
        ])->render();

        expect(substr_count($html, 'href="'.route('tenant.storefront.cart', absolute: false).'"'))->toBe(1);
        expect($html)->toContain('Mon panier');
    }
});
