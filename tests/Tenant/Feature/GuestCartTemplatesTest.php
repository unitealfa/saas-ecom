<?php

use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Validation\ValidationException;

test('cart templates expose the supported layouts', function (): void {
    $registry = app(TemplateRegistry::class);
    $layouts = [];
    foreach ($registry->forFamily('cart') as $template) {
        $layouts[$template['id']] = $template['style']['cart_layout'];
        expect($template['sections'])->toBe(['items', 'summary']);
    }

    expect($layouts)->toMatchArray(['classic' => 'stacked', 'compact' => 'compact', 'sidebar' => 'sidebar']);
    expect(fn () => $registry->resolve('cart', 'unknown'))->toThrow(ValidationException::class);
});

test('cart layouts retain quantity, removal and summary controls', function (): void {
    $line = ['uuid' => 'test-line', 'name' => 'Article test', 'variant' => 'Bleu',
        'customization' => null, 'quote' => ['subtotal' => '100.00'], 'image' => null, 'url' => null];
    foreach (['stacked', 'compact', 'sidebar'] as $layout) {
        $html = view('storefront.cart.items', ['lines' => [$line + ['quantity' => 2]],
            'currency' => 'DZD', 'cartLayout' => $layout])->render();
        $summary = view('storefront.cart.summary', ['lines' => [$line], 'total' => '100.00',
            'currency' => 'DZD', 'cartLayout' => $layout, 'expires_at' => null])->render();
        expect($html)->toContain('Article test', 'Mettre à jour', 'Retirer', 'name="quantity"');
        expect($summary)->toContain('Récapitulatif', '100.00', 'DZD');
    }
});
