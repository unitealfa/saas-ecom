<?php

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Storefront\CheckoutPreparationController;
use App\Http\Controllers\Tenant\Admin\Orders\OrderController;
use App\Http\Middleware\Tenant\EnsureStorefrontCustomer;
use App\Models\Central\Domains\Domain;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Customers\Customer;
use App\Models\Tenant\Users\User as TenantUser;
use App\Models\User;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Tenant\Orders\CartCheckout;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use App\Services\Tenant\Storefront\GuestCart;
use App\Services\Tenant\Storefront\LandingPageMarkup;
use Database\Factories\Central\DomainFactory;
use Database\Seeders\Central\FreePlanSeeder;
use Database\Seeders\Central\LandingPageQuotaFeatureSeeder;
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
            'phone' => '0555000000', 'delivery_mode' => 2, ...$geo]);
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
            expect($review['shipping'])->toBeNull()->and($review['total'])->toBeNull()
                ->and($review['contact']['delivery_mode'])->toBe(2)
                ->and(array_intersect(['carrier_uuid', 'pickup_point_uuid', 'carrier_snapshot'], array_keys($review['contact'])))->toBe([])
                ->and($review['customer'])->toBe($customer->uuid);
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
            ->and($db->table('order_items')->value('tax_snapshot'))->toBe('{}')
            ->and($db->table('order_revisions')->value('delivery_mode'))->toBe(2)
            ->and($db->table('order_revisions')->value('address'))->toBeNull()
            ->and($db->table('order_revisions')->value('pickup_point_uuid'))->toBeNull()
            ->and($db->table('order_revisions')->value('carrier_uuid'))->toBeNull()
            ->and($db->table('order_revisions')->value('carrier_snapshot'))->toBeNull()
            ->and($db->table('order_revisions')->value('pickup_point_snapshot'))->toBeNull()
            ->and($db->table('order_revisions')->value('customer_shipping_fee'))->toBeNull();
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
        foreach (['shop.orders.view', 'shop.orders.cancel', 'shop.orders.confirm'] as $code) {
            $permission = $db->table('permissions')->where('name', $code)->where('guard_name', 'tenant')->first();
            $db->table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_type' => $actor->getMorphClass(),
                'model_id' => $actor->id, 'assigned_at' => $now, 'expires_at' => $now->copy()->addYear()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(fn () => $cancellation->cancel($actor->fresh(), $uuid, 1, null))
            ->toThrow(ValidationException::class);
        expect($db->table('orders')->where('uuid', $uuid)->value('cancelled_at'))->toBeNull();

        $ordersRequest = Request::create('/admin/orders', 'GET');
        $ordersRequest->setUserResolver(fn ($guard = null) => $guard === 'tenant' ? $actor->fresh() : null);
        $ordersResponse = app(OrderController::class)->index($ordersRequest);
        $orderRow = $ordersResponse->getOriginalContent()->getData()['orders']->first();
        expect($orderRow->phone)->toBe('+213555000000')
            ->and($orderRow->applied_subtotal)->toBe('100.00')
            ->and($orderRow->customer_shipping_fee)->toBeNull()
            ->and((int) $orderRow->delivery_mode)->toBe(2)
            ->and($ordersResponse->getOriginalContent()->getData()['canCancel'])->toBeTrue()
            ->and($ordersResponse->getOriginalContent()->getData()['canConfirm'])->toBeTrue();
        auth('tenant')->setUser($actor->fresh());
        $detailResponse = app(OrderController::class)->show(
            $ordersRequest, $uuid, app(PickupPointCatalog::class), app(CustomerShippingRates::class),
        );
        expect($detailResponse->getContent())->toContain('Modifier la livraison')
            ->toContain('Motif obligatoire');

        $cancellation->cancel($actor->fresh(), $uuid, 1, 'Client indisponible');
        $cancellation->cancel($actor->fresh(), $uuid, 1, 'Client indisponible');
        expect((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(0)
            ->and($db->table('orders')->where('uuid', $uuid)->value('cancelled_at'))->not->toBeNull()
            ->and($db->table('orders')->where('uuid', $uuid)->value('cancellation_reason'))->toBe('Client indisponible')
            ->and($db->table('order_history')->where('order_id', $db->table('orders')->where('uuid', $uuid)->value('id'))
                ->where('action', 'cancelled')->where('actor_id', $actor->id)->where('note', 'Client indisponible')->count())->toBe(1);
        $secondUuid = $checkout->submit($customer, $other, $review, true, true);
        $secondOrder = $db->table('orders')->where('uuid', $secondUuid)->first();
        $duplicateSignal = $db->table('order_history')->where('order_id', $secondOrder->id)
            ->where('action', 'possible_duplicate')->first();
        expect($duplicateSignal)->not->toBeNull()
            ->and(json_decode((string) $duplicateSignal->changes, true, flags: JSON_THROW_ON_ERROR))
            ->toHaveKey('related_order_uuid', $uuid)
            ->and((string) $duplicateSignal->changes)->not->toContain('+213555000000');
        $duplicateOrderRequest = Request::create('/admin/orders/'.$secondUuid, 'GET');
        $duplicateOrderRequest->setUserResolver(fn ($guard = null) => $guard === 'tenant' ? $actor->fresh() : null);
        $duplicateOrderResponse = app(OrderController::class)->show(
            $duplicateOrderRequest, $secondUuid, app(PickupPointCatalog::class), app(CustomerShippingRates::class),
        );
        expect($duplicateOrderResponse->getContent())->toContain('Cette alerte ne bloque pas la commande.');
        $duplicateIndexResponse = app(OrderController::class)->index($ordersRequest);
        $duplicateOrderRow = $duplicateIndexResponse->getOriginalContent()->getData()['orders']->getCollection()->firstWhere('uuid', $secondUuid);
        expect((bool) $duplicateOrderRow->has_possible_duplicate)->toBeTrue();
        $revisionUuid = $db->table('order_revisions')->where('id', $secondOrder->current_revision_id)->value('uuid');
        $db->table('shipping_rates')->insert([
            'uuid' => (string) Str::uuid(), 'record_type' => 1, 'delivery_mode' => 1, 'service_type' => 1,
            'province_uuid' => $geo['province_uuid'], 'municipality_uuid' => $geo['municipality_uuid'],
            'amount' => '420.00', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $confirmation = app(OrderConfirmation::class);
        expect(fn () => $confirmation->confirm($actor->fresh(), $secondUuid, 1, $revisionUuid))
            ->toThrow(ValidationException::class);
        $confirmation->defineDelivery($actor->fresh(), $secondUuid, 1, $revisionUuid, [
            'delivery_mode' => 1, 'delivery_source' => 'shop',
            'address' => 'Adresse confirmée avec le client', 'customer_shipping_fee' => '50.00',
        ]);
        $secondOrder = $db->table('orders')->where('uuid', $secondUuid)->first();
        $revisionUuid = $db->table('order_revisions')->where('id', $secondOrder->current_revision_id)->value('uuid');
        $detailRequest = Request::create('/admin/orders/'.$secondUuid, 'GET');
        $detailRequest->setUserResolver(fn ($guard = null) => $guard === 'tenant' ? $actor->fresh() : null);
        $definedDeliveryResponse = app(OrderController::class)->show(
            $detailRequest, $secondUuid, app(PickupPointCatalog::class), app(CustomerShippingRates::class),
        );
        expect($definedDeliveryResponse->getContent())->toContain('Valider</button>')
            ->toContain('Annuler la commande');
        $shopDeliverySnapshot = json_decode(
            (string) $db->table('order_revisions')->where('uuid', $revisionUuid)->value('carrier_snapshot'),
            true, flags: JSON_THROW_ON_ERROR,
        );
        $confirmation->confirm($actor->fresh(), $secondUuid, 2, $revisionUuid);
        $confirmation->confirm($actor->fresh(), $secondUuid, 2, $revisionUuid);
        expect((int) $db->table('orders')->where('uuid', $secondUuid)->value('commercial_status'))->toBe(2)
            ->and($shopDeliverySnapshot['type'])->toBe('shop_delivery')
            ->and($shopDeliverySnapshot['rate']['service'])->toBe('delivery')
            ->and($shopDeliverySnapshot['rate']['amount'])->toBe('420.00')
            ->and($db->table('order_revisions')->where('uuid', $revisionUuid)->value('carrier_uuid'))->toBeNull()
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1)
            ->and($db->table('stock_movements')->where('variant_id', $variant)->count())->toBe(6)
            ->and($db->table('order_revisions')->where('order_id', $secondOrder->id)->count())->toBe(2);
        $confirmedOrder = $db->table('orders')->where('uuid', $secondUuid)->first();
        expect(fn () => $cancellation->cancel($actor->fresh(), $secondUuid, (int) $confirmedOrder->lock_version, 'Test refus'))
            ->toThrow(ValidationException::class)
            ->and($db->table('orders')->where('uuid', $secondUuid)->value('cancelled_at'))->toBeNull()
            ->and((int) $db->table('product_variants')->where('id', $variant)->value('reserved_stock'))->toBe(1);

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
            'phone' => '0555000000', 'delivery_mode' => 1,
            'address' => 'Adresse client réelle', ...$geo]);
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
            expect($review['shipping'])->toBeNull()->and($review['total'])->toBeNull()
                ->and($review['contact']['delivery_mode'])->toBe(1)
                ->and($review['customer'])->toBeNull();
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
            ->and($db->table('order_items')->value('tax_snapshot'))->toBe('{}')
            ->and($db->table('order_revisions')->value('delivery_mode'))->toBe(1)
            ->and($db->table('order_revisions')->value('pickup_point_uuid'))->toBeNull()
            ->and($db->table('order_revisions')->value('pickup_point_snapshot'))->toBeNull()
            ->and($db->table('order_revisions')->value('address'))->toBe('Adresse client réelle')
            ->and($db->table('order_revisions')->value('customer_shipping_fee'))->toBeNull()
            ->and($db->table('order_revisions')->value('order_total'))->toBeNull();
        expect($db->table('orders')->value('customer_id'))->toBeNull()
            ->and($db->table('customers')->count())->toBe(0);
        $db->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => true]);
        expect(fn () => $checkout->submit(null, $token, $review, true, true))->toThrow(ValidationException::class);
    });
});

test('real storefront cart POST accepts products and returns a readable guest cookie', function (): void {
    $geo = shopProfileGeography();
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $this->seed(FreePlanSeeder::class);
    $plan = Plan::where('is_default', true)->sole();
    foreach ([
        Feature::LANDING_PAGES_CODE => 3,
        Feature::LANDING_PAGES_PER_PRODUCT_CODE => 1,
        Feature::LANDING_PAGE_URLS_CODE => 2,
    ] as $code => $limit) {
        $feature = Feature::where('code', $code)->sole();
        PlanFeature::updateOrCreate(['plan_id' => $plan->id, 'feature_id' => $feature->id], [
            'is_active' => true, 'limit' => $limit,
        ]);
    }
    $owner = User::factory()->create();
    app(DefaultSubscription::class)->ensure($owner);
    $tenant = Tenant::factory()->create(['user_id' => $owner->id]);
    $tenant->forceFill(['status' => TenantStatus::ACTIVE])->save();
    $domain = DomainFactory::new()->create([
        'tenant_id' => $tenant->id,
        'domain' => $tenant->slug.'.aydra.localhost',
        'is_primary' => true,
        'verification_status' => VerificationStatusEnum::VERIFIED,
        'verified_at' => now(),
    ]);

    $products = $tenant->run(function (): array {
        $db = DB::connection('tenant');
        $now = now();
        $category = $db->table('categories')->insertGetId([
            'uuid' => (string) Str::uuid(), 'record_type' => 1, 'name' => 'Test', 'slug' => 'test',
            'position' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $created = [];

        foreach ([['simple', false], ['custom', true]] as [$suffix, $allowsCustomization]) {
            $uuid = (string) Str::uuid();
            $productId = $db->table('products')->insertGetId([
                'uuid' => $uuid, 'category_id' => $category, 'name' => 'Produit '.$suffix, 'slug' => $suffix,
                'type' => 1, 'allows_customization' => $allowsCustomization, 'sale_unit' => 'pièce', 'status' => 2,
                'published_at' => $now, 'is_featured' => false, 'indexable' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $variantUuid = (string) Str::uuid();
            $variantId = $db->table('product_variants')->insertGetId([
                'uuid' => $variantUuid, 'product_id' => $productId, 'label' => 'Standard', 'sku' => strtoupper($suffix),
                'combination_signature' => hash('sha256', $suffix), 'sale_price' => '100.00', 'unit_cost' => '50.00',
                'physical_stock' => 2, 'reserved_stock' => 0, 'quarantine_stock' => 0,
                'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->table('stock_movements')->insert([
                'uuid' => (string) Str::uuid(), 'variant_id' => $variantId, 'variant_sequence' => 1,
                'type' => 1, 'physical_delta' => 2, 'reserved_delta' => 0, 'quarantine_delta' => 0,
                'return_received_delta' => 0, 'return_restocked_delta' => 0, 'return_lost_delta' => 0,
                'return_missing_delta' => 0, 'physical_before' => 0, 'physical_after' => 2,
                'reserved_before' => 0, 'reserved_after' => 0, 'quarantine_before' => 0, 'quarantine_after' => 0,
                'unit_cost_snapshot' => '50.00', 'loss_amount' => '0.00', 'operation_key' => 'opening:'.$suffix,
                'correlation_id' => (string) Str::uuid(), 'created_at' => $now,
            ]);
            $created[$suffix] = ['product' => $uuid, 'variant' => $variantUuid];
        }
        $db->table('content_pages')->insert([
            'uuid' => (string) Str::uuid(), 'product_id' => $db->table('products')->where('slug', 'simple')->value('id'),
            'page_kind' => 2, 'slug' => 'produit-simple-test', 'title' => 'Page produit test',
            'content' => json_encode(['template' => 'classic',
                'html' => '<p>Page de test</p>'.LandingPageMarkup::FORM_SNIPPET, 'css' => '']),
            'indexable' => true, 'is_published' => true, 'published_at' => $now, 'version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $created['landing_slug'] = 'produit-simple-test';
        $db->table('content_pages')->insert([
            'uuid' => (string) Str::uuid(), 'page_kind' => 1, 'type' => 'sales-terms',
            'slug' => 'conditions-de-vente', 'title' => 'Conditions',
            'content' => json_encode(['text' => 'Conditions de test']), 'indexable' => true,
            'is_published' => true, 'published_at' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $created;
    });

    $base = rtrim($domain->publicUrl(), '/');
    $this->get($base.'/produits/'.$products['simple']['product'])
        ->assertOk()
        ->assertSee('Ajouter au panier')
        ->assertSee('data-cart-add', false)
        ->assertSee('data-cart-checkout', false);
    $this->get($base.'/pages/'.$products['landing_slug'])->assertOk()
        ->assertSee('Page de test')->assertSee('data-cart-add', false);

    $simpleResponse = $this->withCredentials()->postJson(
        $base.'/panier/produits/'.$products['simple']['product'],
        ['variant_uuid' => $products['simple']['variant'], 'quantity' => 1, 'customization' => null],
    );
    $simpleResponse->assertOk()->assertJsonPath('message', 'Produit ajouté au panier.')->assertCookieNotExpired(GuestCart::COOKIE);
    $cookie = $simpleResponse->getCookie(GuestCart::COOKIE);
    expect($cookie)->not->toBeNull();
    $token = $cookie->getValue();
    $landingCartResponse = $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->postJson(
        $base.'/panier/produits/'.$products['simple']['product'],
        ['variant_uuid' => $products['simple']['variant'], 'quantity' => 1, 'customization' => null],
    );
    $landingCartResponse->assertOk()->assertJsonPath('message', 'Produit ajouté au panier.');
    $tenant->run(function (): void {
        expect(DB::connection('tenant')->table('shop_carriers')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('shipping_rates')->count())->toBe(0);
    });
    $tenant->run(function (): void {
        expect((bool) DB::connection('tenant')->table('shop')->where('tenant_uuid', tenant()->uuid)->value('checkout_requires_account'))
            ->toBeFalse();
    });
    $this->withCookie(GuestCart::COOKIE, $token)->get($base.'/commande/preparer')
        ->assertOk()->assertSee('name="delivery_mode"', false)
        ->assertDontSee('name="carrier_uuid"', false)
        ->assertDontSee('name="pickup_point_uuid"', false)
        ->assertSee('Les détails et frais de livraison seront confirmés par la boutique.');
    $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->post($base.'/commande/preparer', [
        'first_name' => 'Client', 'last_name' => 'Test', 'phone' => '0555000000',
        'delivery_mode' => 1, 'province_uuid' => $geo['province_uuid'], 'municipality_uuid' => $geo['municipality_uuid'],
    ])->assertUnprocessable()->assertSee('Saisissez une adresse de livraison à domicile.');
    $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->post($base.'/commande/preparer', [
        'first_name' => 'Client', 'last_name' => 'Test', 'phone' => '0555000000',
        'delivery_mode' => 2, 'province_uuid' => $geo['province_uuid'], 'municipality_uuid' => (string) Str::uuid(),
    ])->assertUnprocessable()->assertSee('Choisissez une commune de la wilaya sélectionnée.');
    $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->post($base.'/commande/preparer', [
        'first_name' => 'Client', 'last_name' => 'Test', 'phone' => '0555000000',
        'delivery_mode' => 2,
        'province_uuid' => $geo['province_uuid'], 'municipality_uuid' => $geo['municipality_uuid'],
    ])->assertOk()->assertSee('Frais de livraison à confirmer par la boutique.')
        ->assertSee('Le total final dépendra des frais de livraison convenus avec la boutique.')
        ->assertSee('La boutique choisira le bureau avec vous.');

    $tenant->run(function (): void {
        DB::connection('tenant')->table('shop')->where('tenant_uuid', tenant()->uuid)->update(['checkout_requires_account' => true]);
    });

    $customResponse = $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->postJson(
        $base.'/panier/produits/'.$products['custom']['product'],
        ['variant_uuid' => $products['custom']['variant'], 'quantity' => 1, 'customization' => 'Gravure de test'],
    );
    $customResponse->assertOk()->assertJsonPath('message', 'Produit ajouté au panier.');
    $this->withCookie(GuestCart::COOKIE, $token)->get($base.'/commande/preparer')
        ->assertRedirect(route('tenant.storefront.customer.login', absolute: false));

    $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->get($base.'/panier')
        ->assertOk()->assertSee('Produit simple')->assertSee('Produit custom')->assertSee('Gravure de test');

    $expiredCartId = $tenant->run(function () use ($token): int {
        $db = DB::connection('tenant');
        $visitorId = $db->table('visitors')->where('token_hash', hash('sha256', $token))->value('id');
        $cart = $db->table('carts')->where('visitor_id', $visitorId)->where('status', 1)->sole();
        $db->table('carts')->where('id', $cart->id)->update([
            'last_activity_at' => now()->subDays(8), 'expires_at' => now()->subSecond(),
        ]);

        return (int) $cart->id;
    });
    $renewedResponse = $this->withCredentials()->withCookie(GuestCart::COOKIE, $token)->postJson(
        $base.'/panier/produits/'.$products['simple']['product'],
        ['variant_uuid' => $products['simple']['variant'], 'quantity' => 1, 'customization' => null],
    );
    $renewedResponse->assertOk()->assertCookieNotExpired(GuestCart::COOKIE);

    $cartState = $tenant->run(function () use ($expiredCartId): array {
        $db = DB::connection('tenant');
        $active = $db->table('carts')->where('visitor_id', $db->table('carts')->where('id', $expiredCartId)->value('visitor_id'))
            ->where('status', 1)->sole();

        return [
            'expired_status' => (int) $db->table('carts')->where('id', $expiredCartId)->value('status'),
            'active_cart_id' => (int) $active->id,
            'expired_lines' => $db->table('cart_items')->where('cart_id', $expiredCartId)->count(),
        ];
    });
    expect($cartState['expired_status'])->toBe(3)
        ->and($cartState['active_cart_id'])->not->toBe($expiredCartId)
        ->and($cartState['expired_lines'])->toBe(2);
    $this->withCookie(GuestCart::COOKIE, $token)->get($base.'/panier')
        ->assertOk()->assertSee('Produit simple')->assertDontSee('Produit custom');
});
