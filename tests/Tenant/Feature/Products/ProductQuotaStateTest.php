<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\User;
use App\Services\Tenant\Storefront\PublicCatalog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\TestCase;

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

test('public product details respect publication, active variants and quota isolation', function (): void {
    $this->withoutVite();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);

    $tenant->run(function (): void {
        $category = Category::forceCreate(['record_type' => 1, 'name' => 'Mode', 'slug' => 'mode', 'position' => 0, 'is_active' => true]);
        $product = Product::forceCreate(['category_id' => $category->id, 'name' => 'Sac', 'slug' => 'sac', 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce', 'status' => 2, 'published_at' => now(), 'is_featured' => false, 'indexable' => true]);
        ProductVariant::forceCreate(['product_id' => $product->id, 'label' => 'Standard', 'sku' => 'sac-1',
            'combination_signature' => ProductVariant::standardCombinationSignature(), 'sale_price' => '1200.00', 'unit_cost' => '500.00',
            'physical_stock' => 0, 'reserved_stock' => 0, 'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0]);

        $catalog = app(PublicCatalog::class);
        $result = $catalog->product($product->uuid, 'DZD');
        expect($result['name'])->toBe('Sac')
            ->and($result['variants'])->toHaveCount(1)
            ->and($result['variants'][0]['price'])->toBe('1200.00')
            ->and($result['variants'][0])->not->toHaveKey('unit_cost');
        $html = view('storefront.products.show', [
            'profile' => ['shop_name' => 'Boutique test', 'locale' => 'fr'],
            'templates' => [], 'categories' => [], 'product' => $result, 'salesTerms' => null,
            'orderForm' => app(\App\Services\Tenant\Storefront\OrderFormPreparation::class)->definition($product->uuid, 'DZD'),
        ])->render();
        expect($html)->toContain('Sac', '1200.00', 'disabled')
            ->not->toContain('500.00');

        $standard = $product->variants()->firstOrFail();
        expect($result['variants'][0])->not->toHaveKey('available_stock')
            ->and($catalog->product($product->uuid, 'DZD', true)['variants'][0]['available_stock'])->toBe(0)
            ->and($catalog->quote($product->uuid, $standard->uuid, 3, true)['available_stock'])->toBe(0)
            ->and($catalog->quote($product->uuid, $standard->uuid, 3))->not->toHaveKey('available_stock');
        expect($result['options'])->toBe([])
            ->and($result['variants'][0]['option_values'])->toBe([])
            ->and($catalog->quote($product->uuid, $standard->uuid, 3)['subtotal'])->toBe('3600.00');
        expect(fn () => $catalog->quote($product->uuid, $standard->uuid, 0))->toThrow(\Illuminate\Validation\ValidationException::class);
        \App\Models\Tenant\Products\ProductPromotion::forceCreate([
            'product_id' => $product->id, 'variant_id' => $standard->id, 'name' => 'Remise quantité',
            'discount_type' => 1, 'value' => '10.00', 'minimum_quantity' => 3, 'priority' => 1, 'is_active' => true,
        ]);
        expect($catalog->quote($product->uuid, $standard->uuid, 2)['subtotal'])->toBe('2400.00')
            ->and($catalog->quote($product->uuid, $standard->uuid, 3)['subtotal'])->toBe('3240.00')
            ->and($catalog->quote($product->uuid, $standard->uuid, 2)['promotion'])->toBeNull()
            ->and($catalog->quote($product->uuid, $standard->uuid, 3)['promotion']['label'])->toBe('Remise quantité');

        // A scheduled offer is not a currently active discount. Verify all public price paths.
        $scheduled = \App\Models\Tenant\Products\ProductPromotion::forceCreate([
            'product_id' => $product->id, 'name' => 'Remise 50 %', 'discount_type' => 1,
            'value' => '50.00', 'minimum_quantity' => 1, 'priority' => 0, 'is_active' => true,
            'started_at' => now()->addHour(),
        ]);
        expect($catalog->quote($product->uuid, $standard->uuid, 1)['price'])->toBe('1200.00')
            ->and($catalog->quote($product->uuid, $standard->uuid, 1)['promotion'])->toBeNull();
        $scheduled->forceFill(['started_at' => now()->subMinute()])->save();
        expect($catalog->quote($product->uuid, $standard->uuid, 1)['price'])->toBe('600.00')
            ->and($catalog->quote($product->uuid, $standard->uuid, 3)['subtotal'])->toBe('1800.00')
            ->and($catalog->product($product->uuid, 'DZD')['variants'][0]['price'])->toBe('600.00')
            ->and($catalog->products($category, 'DZD')->items()[0]['price'])->toBe('600.00');
        $publicPromotion = $catalog->quote($product->uuid, $standard->uuid, 1)['promotion'];
        expect($publicPromotion)->toBe(['label' => 'Remise 50 %', 'discount_percentage' => '50.00', 'discount_amount' => '600.00']);
        $promoted = $catalog->product($product->uuid, 'DZD')['variants'][0];
        expect($promoted['promotion'])->toBe($publicPromotion);
        $priceMarkup = view('storefront.components.product-detail-price', ['pricedVariant' => $promoted, 'currency' => 'DZD'])->render();
        expect($priceMarkup)->toContain('Remise 50 %', '-50 %', '600.00 DZD', '1200.00 DZD', 'Économisez');

        $scheduled->forceFill(['started_at' => now()->subHour(), 'ended_at' => now()->subMinute()])->save();
        expect($catalog->quote($product->uuid, $standard->uuid, 1)['price'])->toBe('1200.00')
            ->and($catalog->quote($product->uuid, $standard->uuid, 1)['promotion'])->toBeNull();
        expect(\App\Services\Tenant\Products\PromotionSchedule::utc('2026-12-16T13:00', 'started_at'))->toBe('2026-12-16 12:00:00')
            ->and(\App\Services\Tenant\Products\PromotionSchedule::utc(null, 'started_at'))->toBeNull();
        expect(fn () => \App\Services\Tenant\Products\PromotionSchedule::utc('2026-02-30T13:00', 'started_at'))
            ->toThrow(\Illuminate\Validation\ValidationException::class);


        $db = \Illuminate\Support\Facades\DB::connection('tenant');
        $axisUuid = (string) \Illuminate\Support\Str::uuid();
        $valueUuid = (string) \Illuminate\Support\Str::uuid();
        $axis = $db->table('product_options')->insertGetId(['uuid' => $axisUuid, 'product_id' => $product->id,
            'record_type' => 1, 'name' => 'Matière', 'display_type' => 3, 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $value = $db->table('product_options')->insertGetId(['uuid' => $valueUuid, 'product_id' => $product->id,
            'parent_id' => $axis, 'record_type' => 2, 'name' => 'Coton', 'identity_code' => 'coton', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $standard->forceFill(['is_active' => false])->save();
        $newVariant = ProductVariant::forceCreate(['product_id' => $product->id, 'label' => 'Coton', 'sku' => 'sac-coton',
            'combination_signature' => ProductVariant::combinationSignature([$axisUuid => $valueUuid]), 'sale_price' => '1500.00', 'unit_cost' => '500.00',
            'physical_stock' => 0, 'reserved_stock' => 0, 'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0]);
        $db->table('variant_option_values')->insert(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'product_id' => $product->id,
            'variant_id' => $newVariant->id, 'option_id' => $axis, 'value_id' => $value, 'created_at' => now(), 'updated_at' => now()]);
        $configured = $catalog->product($product->uuid, 'DZD');
        expect($configured['options'][0]['name'])->toBe('Matière')
            ->and($configured['options'][0]['values'][0]['uuid'])->toBe($valueUuid)
            ->and($configured['variants'][0]['option_values'])->toBe([$axisUuid => $valueUuid])
            ->and($catalog->quote($product->uuid, $newVariant->uuid, 2)['subtotal'])->toBe('3000.00');
        expect(fn () => $catalog->quote($product->uuid, $standard->uuid, 1))->toThrow(ModelNotFoundException::class);

        $product->forceFill(['quota_disabled_at' => now()])->save();
        expect(fn () => $catalog->product($product->uuid, 'DZD'))->toThrow(ModelNotFoundException::class);
        expect(fn () => $catalog->quote($product->uuid, $newVariant->uuid, 1))->toThrow(ModelNotFoundException::class);
    });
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
