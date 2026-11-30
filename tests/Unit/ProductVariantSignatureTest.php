<?php

use App\Models\Tenant\Products\ProductVariant;

test('the standard variant uses a stable versioned empty combination signature', function (): void {
    expect(ProductVariant::standardCombinationSignature())
        ->toBe(hash('sha256', '{"version":1,"options":[]}'));
});
