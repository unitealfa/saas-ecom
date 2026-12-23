<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\User;
use App\Services\Tenant\Storefront\OrderFormPreparation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/../../../Support/ShopProfileFixtures.php';

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('the universal order preparation validates without persisting visitor or order data', function (): void {
    $geography = shopProfileGeography();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function () use ($geography): void {
        $category = Category::forceCreate(['record_type' => 1, 'name' => 'Test', 'slug' => 'test', 'position' => 0, 'is_active' => true]);
        $product = Product::forceCreate(['category_id' => $category->id, 'name' => 'Produit test', 'slug' => 'produit-test', 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce', 'status' => 2, 'published_at' => now(), 'is_featured' => false, 'indexable' => true]);
        $variant = ProductVariant::forceCreate(['product_id' => $product->id, 'label' => 'Standard', 'sku' => 'test-standard',
            'combination_signature' => ProductVariant::standardCombinationSignature(), 'sale_price' => '1200.00', 'unit_cost' => '500.00',
            'physical_stock' => 0, 'reserved_stock' => 0, 'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0]);
        $service = app(OrderFormPreparation::class);
        $input = [...$geography, 'last_name' => 'TEST', 'first_name' => 'FICTIF', 'phone' => '0550000000', 'address' => 'Adresse fictive',
            'items' => [['variant_uuid' => $variant->uuid, 'quantity' => 2]]];
        $db = DB::connection('tenant');
        $tables = ['orders', 'order_items', 'carts', 'cart_items', 'visitors', 'visit_sessions', 'navigation_events', 'stock_movements', 'sales_terms_acceptances'];
        $before = collect($tables)->mapWithKeys(fn (string $table) => [$table => $db->table($table)->count()])->all();
        $stock = $variant->refresh()->getRawOriginal();
        $definition = $service->definition($product->uuid, 'DZD');
        expect($definition['checkout_enabled'])->toBeFalse()
            ->and($definition['terms_required_for_future_checkout'])->toBeTrue()
            ->and($definition['product']['options'])->toBe([])
            ->and($definition['product']['allows_customization'])->toBeFalse();
        $markup = view('storefront.components.order-preparation', ['orderForm' => $definition])->render();
        expect($markup)->toContain('data-order-lines', 'data-contact="last_name"', 'data-contact="phone"', 'data-province', 'data-municipality', 'data-order-submit', 'disabled', $geography['province_uuid'])
            ->not->toContain('<form', 'name="phone"', 'name="address"', 'name="last_name"', 'data-customization', 'data-retry-quote', 'Actualiser le prix');
        $quote = $service->validatePreview($product->uuid, 'DZD', $input);
        expect($quote['subtotal'])->toBe('2400.00')
            ->and($quote['checkout_enabled'])->toBeFalse()
            ->and($quote['terms_acceptance_recorded'])->toBeFalse()
            ->and($quote)->not->toHaveKey('phone')
            ->and($quote)->not->toHaveKey('address');

        foreach (['last_name', 'first_name', 'phone', 'province_uuid', 'municipality_uuid'] as $field) {
            $invalid = $input;
            unset($invalid[$field]);
            expect(fn () => $service->validatePreview($product->uuid, 'DZD', $invalid))->toThrow(ValidationException::class);
        }
        $withoutAddress = $input;
        unset($withoutAddress['address']);
        expect($service->validatePreview($product->uuid, 'DZD', $withoutAddress)['subtotal'])->toBe('2400.00');
        foreach ([null, '', '   '] as $address) {
            expect($service->validatePreview($product->uuid, 'DZD', array_replace($input, ['address' => $address]))['subtotal'])->toBe('2400.00');
        }
        expect(fn () => $service->validatePreview($product->uuid, 'DZD', array_replace($input, ['address' => str_repeat('a', 1001)])))->toThrow(ValidationException::class);
        expect($markup)->toContain('Adresse complète (facultatif)')->not->toContain('data-contact="address" required');
        foreach ([0, -1, 1.5, '2.0', true, 2147483648] as $quantity) {
            $invalid = $input;
            $invalid['items'][0]['quantity'] = $quantity;
            expect(fn () => $service->validatePreview($product->uuid, 'DZD', $invalid))->toThrow(ValidationException::class);
        }
        foreach (['phone' => '+33123456789', 'province_uuid' => (string) Str::uuid(), 'email' => 'test@example.invalid', 'price' => '0.00', 'terms_accepted' => true] as $key => $value) {
            expect(fn () => $service->validatePreview($product->uuid, 'DZD', array_replace($input, [$key => $value])))->toThrow(ValidationException::class);
        }
        $invalid = $input;
        $invalid['items'][0]['variant_uuid'] = (string) Str::uuid();
        expect(fn () => $service->validatePreview($product->uuid, 'DZD', $invalid))->toThrow(ValidationException::class);
        $invalid = $input;
        $invalid['items'][0]['customization'] = 'Texte non autorisé';
        expect(fn () => $service->validatePreview($product->uuid, 'DZD', $invalid))->toThrow(ValidationException::class);
        $multi = $input;
        $multi['items'][] = ['variant_uuid' => $variant->uuid, 'quantity' => 3];
        expect($service->validatePreview($product->uuid, 'DZD', $multi)['subtotal'])->toBe('6000.00');
        $custom = Product::forceCreate(['category_id' => $category->id, 'name' => 'Produit personnalisé', 'slug' => 'custom-test', 'type' => 2,
            'allows_customization' => true, 'customization_instructions' => 'Indiquez le texte', 'sale_unit' => 'pièce', 'status' => 2,
            'published_at' => now(), 'is_featured' => false, 'indexable' => true]);
        $customVariant = ProductVariant::forceCreate(['product_id' => $custom->id, 'label' => 'Standard', 'sku' => 'custom-standard',
            'combination_signature' => ProductVariant::standardCombinationSignature(), 'sale_price' => '500.00', 'unit_cost' => '100.00',
            'physical_stock' => 0, 'reserved_stock' => 0, 'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0]);
        expect(fn () => $service->validatePreview($custom->uuid, 'DZD', $input))->toThrow(ValidationException::class);
        $customInput = $input;
        $customInput['items'][0]['variant_uuid'] = $customVariant->uuid;
        $customDefinition = $service->definition($custom->uuid, 'DZD');
        expect($customDefinition['product']['allows_customization'])->toBeTrue();
        expect(view('storefront.components.order-preparation', ['orderForm' => $customDefinition])->render())
            ->toContain('data-customization required', 'Indiquez le texte');
        expect(fn () => $service->validatePreview($custom->uuid, 'DZD', $customInput))->toThrow(ValidationException::class);
        $customInput['items'][0]['customization'] = '   ';
        expect(fn () => $service->validatePreview($custom->uuid, 'DZD', $customInput))->toThrow(ValidationException::class);
        $customInput['items'][0]['customization'] = 'Texte fictif';
        $customQuote = $service->validatePreview($custom->uuid, 'DZD', $customInput);
        expect($customQuote['subtotal'])->toBe('1000.00')
            ->and($customQuote['items'][0])->not->toHaveKey('customization');
        $custom->forceFill(['quota_disabled_at' => now()])->save();
        expect(fn () => $service->definition($custom->uuid, 'DZD'))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        expect(collect($tables)->mapWithKeys(fn (string $table) => [$table => $db->table($table)->count()])->all())->toBe($before)
            ->and($variant->refresh()->getRawOriginal())->toBe($stock);
    });
});
