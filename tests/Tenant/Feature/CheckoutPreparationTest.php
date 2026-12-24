<?php

test('cart summary links to preparation only for available articles', function (): void {
    $data = ['lines' => [['quote' => ['subtotal' => '100.00']]], 'total' => '100.00',
        'currency' => 'DZD', 'cartLayout' => 'stacked', 'expires_at' => null];
    expect(view('storefront.cart.summary', $data)->render())
        ->toContain(route('tenant.storefront.checkout.prepare', absolute: false), 'Passer commande');

    $data['lines'][] = ['quote' => null];
    $html = view('storefront.cart.summary', $data)->render();

    expect($html)
        ->not->toContain(route('tenant.storefront.checkout.prepare', absolute: false))
        ->toMatch('/<button\b[^>]*\bdisabled\b[^>]*>\s*Passer commande\s*<\/button>/');
});

test('checkout preparation has separate read and review routes', function (): void {
    expect(\Illuminate\Support\Facades\Route::has('tenant.storefront.checkout.prepare'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Route::has('tenant.storefront.checkout.review'))->toBeTrue();
});
