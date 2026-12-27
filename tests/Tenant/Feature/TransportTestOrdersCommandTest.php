<?php

use Illuminate\Support\Facades\Artisan;

test('transport fixtures are refused outside the verified local runtime', function (): void {
    expect(app()->environment('testing'))->toBeTrue();
    $exit = Artisan::call('aydra:demo-orders', ['--apply' => true]);

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Réservé au runtime Docker DEV local vérifié.');
});
