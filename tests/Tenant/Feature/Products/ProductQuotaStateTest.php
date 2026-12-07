<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Products\Product;
use App\Models\User;
use Tests\TestCase;

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('a tenant product can retain publication status independently of quota disabling', function (): void {
    $owner = User::factory()->create();
    $tenant = Tenant::factory()->create(['user_id' => $owner->id]);

    $tenant->run(function (): void {
        $product = Product::forceCreate([
            'name' => 'Sac', 'slug' => 'sac', 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 2, 'published_at' => now(), 'is_featured' => false, 'indexable' => true,
        ]);
        $product->forceFill(['quota_disabled_at' => now()])->save();

        $product->refresh();
        expect($product->quota_disabled_at)->not->toBeNull()
            ->and($product->status->value)->toBe(2)
            ->and($product->published_at)->not->toBeNull();

        $draft = Product::forceCreate([
            'name' => 'Brouillon', 'slug' => 'brouillon', 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 1, 'is_featured' => false, 'indexable' => false,
        ]);
        $archived = Product::forceCreate([
            'name' => 'Archivé', 'slug' => 'archive', 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 3, 'is_featured' => false, 'indexable' => false,
        ]);

        expect(Product::quotaCounted()->pluck('id')->all())->toBe([$draft->id])
            ->and($archived->status->value)->toBe(3);
    });
});
