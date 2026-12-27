<?php

use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Storefront\CheckoutPreparationController;
use App\Http\Middleware\Tenant\EnsureStorefrontCustomer;
use App\Models\Central\Domains\Domain;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Customers\Customer;
use App\Models\Tenant\Users\User as TenantUser;
use App\Models\User;
use App\Services\Tenant\Orders\CartCheckout;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
use App\Services\Tenant\Storefront\GuestCart;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Resolvers\DomainTenantResolver;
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

test('a cart checkout creates one order and reserves stock without inventing tax', function (): void {
    $geo = shopProfileGeography();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function () use ($geo): void {
        $db = DB::connection('tenant');
        $now = now();
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['cart_lifetime_days' => 7]);
        $category = $db->table('categories')->insertGetId(['uuid' => (string) Str::uuid(), 'record_type' => 1,
            'name' => 'Catégorie', 'slug' => 'categorie', 'position' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productUuid = (string) Str::uuid();
        $product = $db->table('products')->insertGetId(['uuid' => $productUuid, 'category_id' => $category, 'name' => 'Produit',
            'slug' => 'produit', 'type' => 1, 'allows_customization' => false, 'sale_unit' => 'pièce', 'status' => 2,
            'published_at' => $now, 'is_featured' => false, 'indexable' => true, 'created_at' => $now, 'updated_at' => $now]);
        $variantUuid = (string) Str::uuid();
        $variant = $db->table('product_variants')->insertGetId(['uuid' => $variantUuid, 'product_id' => $product,
            'label' => 'Standard', 'sku' => 'TEST', 'combination_signature' => hash('sha256', 'standard'), 'sale_price' => '100.00',
            'unit_cost' => '50.00', 'physical_stock' => 1, 'reserved_stock' => 0, 'quarantine_stock' => 0,
            'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variant, 'variant_sequence' => 1,
            'type' => 1, 'physical_delta' => 1, 'reserved_delta' => 0, 'quarantine_delta' => 0, 'return_received_delta' => 0,
            'return_restocked_delta' => 0, 'return_lost_delta' => 0, 'return_missing_delta' => 0, 'physical_before' => 0,
            'physical_after' => 1, 'reserved_before' => 0, 'reserved_after' => 0, 'quarantine_before' => 0, 'quarantine_after' => 0,
            'unit_cost_snapshot' => '50.00', 'loss_amount' => '0.00', 'operation_key' => 'opening',
            'correlation_id' => (string) Str::uuid(), 'created_at' => $now]);
        $db->table('shipping_rates')->insert(['uuid' => (string) Str::uuid(), 'province_uuid' => $geo['province_uuid'],
            'record_type' => 1, 'delivery_mode' => 1, 'service_type' => 1, 'amount' => '50.00', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now]);
        $db->table('content_pages')->insert(['uuid' => (string) Str::uuid(), 'page_kind' => 1, 'type' => 'sales-terms',
            'slug' => 'conditions-de-vente', 'title' => 'Conditions', 'content' => json_encode(['text' => 'Conditions de test']),
            'indexable' => true, 'is_published' => true, 'published_at' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $customer = Customer::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Client', 'last_name' => 'Test',
            'email' => 'client@example.test', 'phone' => '+213555000000']);
        $cart = app(GuestCart::class);
        $token = $cart->add(null, $productUuid, $variantUuid, 1, null);
        $session = app('session')->driver('array');
        $session->start();
        $gateRequest = Request::create('/commande/preparer');
        $gateRequest->setLaravelSession($session);
        $middleware = app(EnsureStorefrontCustomer::class);
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => true]);
        expect($middleware->handle($gateRequest, fn () => response('ok'))->isRedirect())->toBeTrue()
            ->and($session->get('customer_return_checkout'))->toBe((string) tenant()->getTenantKey());
        $session->put('customer_tenant', (string) tenant()->getTenantKey());
        auth('customer')->setUser($customer);
        expect($middleware->handle($gateRequest, fn () => response('ok'))->getStatusCode())->toBe(200);
        $request = Request::create('/commande/preparer', 'POST', ['first_name' => 'Client', 'last_name' => 'Test',
            'phone' => '0555000000', 'address' => 'Adresse', ...$geo]);
        $request->setLaravelSession($session);
        $middleware->handle($request, fn () => response('ok'));
        $request->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $request->cookies->set(GuestCart::COOKIE, $token);
        $oldDomain = DomainTenantResolver::$currentDomain;
        DomainTenantResolver::$currentDomain = (new Domain)->forceFill(['verification_status' => VerificationStatusEnum::VERIFIED]);
        try {
            $response = app()->call([app(CheckoutPreparationController::class), 'review'], ['request' => $request]);
            expect($response->getStatusCode())->toBe(200);
            $review = $session->get('checkout_review');
            expect($review['total'])->toBe('150.00')->and($review['customer'])->toBe($customer->uuid);
        } finally {
            DomainTenantResolver::$currentDomain = $oldDomain;
        }
        $checkout = app(CartCheckout::class);
        expect(fn () => $checkout->submit($customer, $token, $review, false, true))->toThrow(ValidationException::class);
        expect(fn () => $checkout->submit($customer, $token, [...$review, 'tenant' => 'other-shop'], true, true))
            ->toThrow(ValidationException::class);
        $withoutTerms = Request::create('/commande', 'POST', ['acknowledge_notice' => '1', 'review_key' => $review['key']]);
        $withoutTerms->setLaravelSession($session);
        $withoutTerms->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        expect(fn () => app(CheckoutPreparationController::class)->submit($withoutTerms, $checkout))->toThrow(ValidationException::class);
        $stale = Request::create('/commande', 'POST', ['accept_terms' => '1', 'acknowledge_notice' => '1', 'review_key' => (string) Str::uuid()]);
        $stale->setLaravelSession($session);
        $stale->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $stale->cookies->set(GuestCart::COOKIE, $token);
        expect(fn () => app(CheckoutPreparationController::class)->submit($stale, $checkout))->toThrow(ValidationException::class)
            ->and($db->table('orders')->count())->toBe(0);
        $submit = Request::create('/commande', 'POST', ['accept_terms' => '1', 'acknowledge_notice' => '1', 'review_key' => $review['key']]);
        $submit->setLaravelSession($session);
        $middleware->handle($submit, fn () => response('ok'));
        $submit->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $submit->cookies->set(GuestCart::COOKIE, $token);
        $response = app(CheckoutPreparationController::class)->submit($submit, $checkout);
        expect($response->isRedirect())->toBeTrue();
        $uuid = $db->table('orders')->value('uuid');
        expect($checkout->submit($customer, $token, $review, true, true))->toBe($uuid)
            ->and($db->table('orders')->count())->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1)
            ->and($db->table('sales_terms_acceptances')->count())->toBe(1)
            ->and($db->table('order_items')->value('tax_snapshot'))->toBe('{}');
        $other = $cart->add(null, $productUuid, $variantUuid, 1, null);
        $review['key'] = (string) Str::uuid();
        $review['lines'] = $cart->read($other)['lines'];
        $wrongDelivery = [...$review, 'shipping' => '49.00'];
        expect(fn () => $checkout->submit($customer, $other, $wrongDelivery, true, true))->toThrow(ValidationException::class)
            ->and($db->table('orders')->count())->toBe(1);
        expect(fn () => $checkout->submit($customer, $other, $review, true, true))->toThrow(ValidationException::class)
            ->and($db->table('orders')->count())->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1);

        $actor = TenantUser::where('central_user_uuid', tenant()->owner->uuid)->firstOrFail();
        $actor->forceFill(['status' => 1, 'membership_status' => 1, 'joined_at' => $now, 'email_verified_at' => $now])->save();
        $db->table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true, 'converted_at' => $now]);
        $cancellation = app(OrderCancellation::class);
        expect(fn () => $cancellation->cancel($actor, $uuid, 1, null))->toThrow(AuthorizationException::class);
        foreach (['shop.orders.cancel', 'shop.orders.confirm'] as $code) {
            $permission = $db->table('permissions')->where('name', $code)->where('guard_name', 'tenant')->first();
            $db->table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_type' => $actor->getMorphClass(),
                'model_id' => $actor->id, 'assigned_at' => $now, 'expires_at' => $now->copy()->addYear()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $cancellation->cancel($actor->fresh(), $uuid, 1, 'Client indisponible');
        $cancellation->cancel($actor->fresh(), $uuid, 1, 'Client indisponible');
        expect((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(0)
            ->and($db->table('orders')->where('uuid', $uuid)->value('cancelled_at'))->not->toBeNull();
        $secondUuid = $checkout->submit($customer, $other, $review, true, true);
        $secondOrder = $db->table('orders')->where('uuid', $secondUuid)->first();
        $revisionUuid = $db->table('order_revisions')->where('id', $secondOrder->current_revision_id)->value('uuid');
        $confirmation = app(OrderConfirmation::class);
        $confirmation->confirm($actor->fresh(), $secondUuid, 1, $revisionUuid);
        $confirmation->confirm($actor->fresh(), $secondUuid, 1, $revisionUuid);
        expect((int) $db->table('orders')->where('uuid', $secondUuid)->value('commercial_status'))->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1)
            ->and($db->table('stock_movements')->where('variant_id', $variant)->count())->toBe(4);
    });
});

test('guest checkout creates an unlinked order and respects the account requirement', function (): void {
    $geo = shopProfileGeography();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function () use ($geo): void {
        $db = DB::connection('tenant');
        $now = now();
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['cart_lifetime_days' => 7]);
        $category = $db->table('categories')->insertGetId(['uuid' => (string) Str::uuid(), 'record_type' => 1,
            'name' => 'Catégorie', 'slug' => 'categorie', 'position' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productUuid = (string) Str::uuid();
        $product = $db->table('products')->insertGetId(['uuid' => $productUuid, 'category_id' => $category, 'name' => 'Produit',
            'slug' => 'produit', 'type' => 1, 'allows_customization' => false, 'sale_unit' => 'pièce', 'status' => 2,
            'published_at' => $now, 'is_featured' => false, 'indexable' => true, 'created_at' => $now, 'updated_at' => $now]);
        $variantUuid = (string) Str::uuid();
        $variant = $db->table('product_variants')->insertGetId(['uuid' => $variantUuid, 'product_id' => $product,
            'label' => 'Standard', 'sku' => 'TEST', 'combination_signature' => hash('sha256', 'standard'), 'sale_price' => '100.00',
            'unit_cost' => '50.00', 'physical_stock' => 1, 'reserved_stock' => 0, 'quarantine_stock' => 0,
            'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variant, 'variant_sequence' => 1,
            'type' => 1, 'physical_delta' => 1, 'reserved_delta' => 0, 'quarantine_delta' => 0, 'return_received_delta' => 0,
            'return_restocked_delta' => 0, 'return_lost_delta' => 0, 'return_missing_delta' => 0, 'physical_before' => 0,
            'physical_after' => 1, 'reserved_before' => 0, 'reserved_after' => 0, 'quarantine_before' => 0, 'quarantine_after' => 0,
            'unit_cost_snapshot' => '50.00', 'loss_amount' => '0.00', 'operation_key' => 'opening',
            'correlation_id' => (string) Str::uuid(), 'created_at' => $now]);
        $db->table('shipping_rates')->insert(['uuid' => (string) Str::uuid(), 'province_uuid' => $geo['province_uuid'],
            'record_type' => 1, 'delivery_mode' => 1, 'service_type' => 1, 'amount' => '50.00', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now]);
        $db->table('content_pages')->insert(['uuid' => (string) Str::uuid(), 'page_kind' => 1, 'type' => 'sales-terms',
            'slug' => 'conditions-de-vente', 'title' => 'Conditions', 'content' => json_encode(['text' => 'Conditions de test']),
            'indexable' => true, 'is_published' => true, 'published_at' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $cart = app(GuestCart::class);
        $token = $cart->add(null, $productUuid, $variantUuid, 1, null);
        $session = app('session')->driver('array');
        $session->start();
        $gateRequest = Request::create('/commande/preparer');
        $gateRequest->setLaravelSession($session);
        $middleware = app(EnsureStorefrontCustomer::class);
        expect((bool) $db->table('shop')->where('tenant_uuid', tenant()->uuid)->value('checkout_requires_account'))->toBeFalse();
        expect($middleware->handle($gateRequest, fn () => response('ok'))->getStatusCode())->toBe(200);
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => true]);
        expect($middleware->handle($gateRequest, fn () => response('ok'))->isRedirect())->toBeTrue();
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => false]);
        $customer = null;
        $request = Request::create('/commande/preparer', 'POST', ['first_name' => 'Client', 'last_name' => 'Test',
            'phone' => '0555000000', 'address' => 'Adresse', ...$geo]);
        $request->setLaravelSession($session);
        $middleware->handle($request, fn () => response('ok'));
        $request->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $request->cookies->set(GuestCart::COOKIE, $token);
        $oldDomain = DomainTenantResolver::$currentDomain;
        DomainTenantResolver::$currentDomain = (new Domain)->forceFill(['verification_status' => VerificationStatusEnum::VERIFIED]);
        try {
            $response = app()->call([app(CheckoutPreparationController::class), 'review'], ['request' => $request]);
            expect($response->getStatusCode())->toBe(200);
            $review = $session->get('checkout_review');
            expect($review['total'])->toBe('150.00')->and($review['customer'])->toBeNull();
        } finally {
            DomainTenantResolver::$currentDomain = $oldDomain;
        }
        $checkout = app(CartCheckout::class);
        expect(fn () => $checkout->submit($customer, $token, $review, false, true))->toThrow(ValidationException::class);
        expect(fn () => $checkout->submit($customer, $token, [...$review, 'tenant' => 'other-shop'], true, true))
            ->toThrow(ValidationException::class);
        $withoutTerms = Request::create('/commande', 'POST', ['acknowledge_notice' => '1', 'review_key' => $review['key']]);
        $withoutTerms->setLaravelSession($session);
        $withoutTerms->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        expect(fn () => app(CheckoutPreparationController::class)->submit($withoutTerms, $checkout))->toThrow(ValidationException::class);
        $stale = Request::create('/commande', 'POST', ['accept_terms' => '1', 'acknowledge_notice' => '1', 'review_key' => (string) Str::uuid()]);
        $stale->setLaravelSession($session);
        $stale->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $stale->cookies->set(GuestCart::COOKIE, $token);
        expect(fn () => app(CheckoutPreparationController::class)->submit($stale, $checkout))->toThrow(ValidationException::class)
            ->and($db->table('orders')->count())->toBe(0);
        $submit = Request::create('/commande', 'POST', ['accept_terms' => '1', 'acknowledge_notice' => '1', 'review_key' => $review['key']]);
        $submit->setLaravelSession($session);
        $middleware->handle($submit, fn () => response('ok'));
        $submit->setUserResolver(fn ($guard = null) => $guard === 'customer' ? $customer : null);
        $submit->cookies->set(GuestCart::COOKIE, $token);
        $response = app(CheckoutPreparationController::class)->submit($submit, $checkout);
        expect($response->isRedirect())->toBeTrue();
        $uuid = $db->table('orders')->value('uuid');
        expect($checkout->submit($customer, $token, $review, true, true))->toBe($uuid)
            ->and($db->table('orders')->count())->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1)
            ->and($db->table('sales_terms_acceptances')->count())->toBe(1)
            ->and($db->table('order_items')->value('tax_snapshot'))->toBe('{}');
        expect($db->table('orders')->value('customer_id'))->toBeNull()
            ->and($db->table('customers')->count())->toBe(0);
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => true]);
        expect(fn () => $checkout->submit(null, $token, $review, true, true))->toThrow(ValidationException::class);
    });
});
