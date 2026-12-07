<?php

use App\Models\Tenant\Products\ProductVariant;

test('the standard variant uses a stable versioned empty combination signature', function (): void {
    expect(ProductVariant::standardCombinationSignature())
        ->toBe(hash('sha256', '{"version":1,"options":[]}'));
});

test('variant signatures are independent of option order and UUID case', function (): void {
    $a = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $b = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $x = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    $y = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    expect(ProductVariant::combinationSignature([$a => $x, $b => $y]))
        ->toBe(ProductVariant::combinationSignature([strtoupper($b) => strtoupper($y), $a => $x]))
        ->not->toBe(ProductVariant::combinationSignature([$a => $y, $b => $x]));
});

test('variant signatures reject malformed identifiers', function (): void {
    ProductVariant::combinationSignature(['invalid' => 'invalid']);
})->throws(InvalidArgumentException::class);
