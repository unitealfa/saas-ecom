<?php

use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\Tenant\Users\StatusEnum;
use App\Http\Controllers\Tenant\Admin\Orders\OrderController;
use App\Http\Controllers\Tenant\CourierWorkspaceController;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Audit\Activity;
use App\Models\Tenant\Permissions\Permission;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Users\User as TenantUser;
use App\Models\User;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
use App\Services\Tenant\Orders\OrderLabels;
use App\Services\Tenant\Orders\OrderStockReservation;
use App\Services\Tenant\Orders\OrderVariantChange;
use App\Services\Tenant\Orders\PrivateCourierDelivery;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use App\Services\Tenant\Shipping\PrivateCourierManagement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

function orderVariantChangeFixture(Tenant $tenant, int $quantity = 1, int $targetPhysicalStock = 5,
    bool $withDeliveryTotal = false): array
{
    return $tenant->run(function () use ($quantity, $targetPhysicalStock, $withDeliveryTotal): array {
        $db = DB::connection('tenant');
        $now = now();
        $suffix = strtolower(Str::random(12));
        $actor = TenantUser::where('central_user_uuid', tenant()->owner->uuid)->firstOrFail();
        $actor->forceFill(['status' => 1, 'membership_status' => 1, 'joined_at' => $now, 'email_verified_at' => $now])->save();
        $db->table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true, 'converted_at' => $now]);
        foreach (['shop.orders.view', 'shop.orders.variants.update', 'shop.orders.products.replace',
            'shop.orders.items.quantity.update', 'shop.orders.items.price.update', 'shop.orders.cancel'] as $code) {
            $permission = Permission::firstOrCreate(['name' => $code, 'guard_name' => 'tenant'], ['label' => $code]);
            $db->table('model_has_permissions')->updateOrInsert([
                'permission_id' => $permission->id, 'model_type' => $actor->getMorphClass(), 'model_id' => $actor->id,
            ], ['assigned_at' => $now, 'expires_at' => $now->copy()->addYear()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $categoryId = $db->table('categories')->insertGetId(['uuid' => (string) Str::uuid(), 'record_type' => 1,
            'name' => 'Test '.$suffix, 'slug' => 'test-'.$suffix, 'position' => 0, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now]);
        $productId = $db->table('products')->insertGetId(['uuid' => (string) Str::uuid(), 'category_id' => $categoryId,
            'name' => 'Produit '.$suffix, 'slug' => 'produit-'.$suffix, 'type' => 1,
            'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 2, 'published_at' => $now, 'is_featured' => false, 'indexable' => true,
            'created_at' => $now, 'updated_at' => $now]);
        $axisUuid = (string) Str::uuid();
        $axisId = $db->table('product_options')->insertGetId(['uuid' => $axisUuid, 'product_id' => $productId,
            'record_type' => 1, 'name' => 'Couleur', 'display_type' => 1, 'position' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $values = [];
        foreach (['Noir', 'Bleu'] as $index => $name) {
            $uuid = (string) Str::uuid();
            $values[] = ['uuid' => $uuid, 'id' => $db->table('product_options')->insertGetId([
                'uuid' => $uuid, 'product_id' => $productId, 'parent_id' => $axisId, 'record_type' => 2,
                'name' => $name, 'identity_code' => strtolower($name), 'position' => $index,
                'created_at' => $now, 'updated_at' => $now,
            ])];
        }
        $variants = [];
        foreach ([['Noir', 'NOIR', 5], ['Bleu', 'BLEU', $targetPhysicalStock]] as $index => [$label, $sku, $physical]) {
            $sku .= '-'.$suffix;
            $uuid = (string) Str::uuid();
            $variantId = $db->table('product_variants')->insertGetId(['uuid' => $uuid, 'product_id' => $productId,
                'label' => $label, 'sku' => $sku,
                'combination_signature' => ProductVariant::combinationSignature([$axisUuid => $values[$index]['uuid']]),
                'sale_price' => '100.00', 'unit_cost' => '50.00', 'physical_stock' => $physical, 'reserved_stock' => 0,
                'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => $index,
                'created_at' => $now, 'updated_at' => $now]);
            $db->table('variant_option_values')->insert(['uuid' => (string) Str::uuid(), 'product_id' => $productId,
                'variant_id' => $variantId, 'option_id' => $axisId, 'value_id' => $values[$index]['id'],
                'created_at' => $now, 'updated_at' => $now]);
            if ($physical > 0) {
                $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variantId,
                    'variant_sequence' => 1, 'type' => 1, 'physical_delta' => $physical, 'reserved_delta' => 0,
                    'quarantine_delta' => 0, 'return_received_delta' => 0, 'return_restocked_delta' => 0,
                    'return_lost_delta' => 0, 'return_missing_delta' => 0, 'physical_before' => 0,
                    'physical_after' => $physical, 'reserved_before' => 0, 'reserved_after' => 0,
                    'quarantine_before' => 0, 'quarantine_after' => 0, 'unit_cost_snapshot' => '50.00',
                    'loss_amount' => '0.00', 'operation_key' => 'opening:'.$sku, 'correlation_id' => (string) Str::uuid(),
                    'created_at' => $now]);
            }
            $variants[] = ['id' => $variantId, 'uuid' => $uuid, 'sku' => $sku];
        }
        $orderUuid = (string) Str::uuid();
        $orderId = $db->table('orders')->insertGetId(['uuid' => $orderUuid, 'number' => strtoupper(str_replace('-', '', $orderUuid)),
            'data_policy_version' => 'v1', 'data_notice_acknowledged_at' => $now, 'order_type' => 1, 'channel' => 1,
            'commercial_status' => 1, 'submission_key' => (string) Str::uuid(), 'submission_hash' => hash('sha256', $orderUuid),
            'lock_version' => 1, 'retention_hold' => false, 'created_at' => $now, 'updated_at' => $now]);
        $revisionUuid = (string) Str::uuid();
        $revisionId = $db->table('order_revisions')->insertGetId(['uuid' => $revisionUuid, 'order_id' => $orderId,
            'province_uuid' => (string) Str::uuid(), 'municipality_uuid' => (string) Str::uuid(), 'revision_number' => 1,
            'currency' => 'DZD', 'country_code' => 'DZ', 'legal_seller_snapshot' => '{}', 'shipping_tax_snapshot' => '{}',
            'recipient_last_name' => 'Client', 'recipient_first_name' => 'Original', 'phone' => '+213555000000',
            'address' => 'Adresse client', 'province_name' => 'Alger', 'municipality_name' => 'Alger', 'delivery_mode' => 1,
            'catalog_subtotal' => (string) (100 * $quantity), 'applied_subtotal' => (string) (100 * $quantity),
            'customer_shipping_fee' => $withDeliveryTotal ? '50.00' : null,
            'shipping_discount' => $withDeliveryTotal ? '5.00' : null,
            'shipping_charge_bearer' => $withDeliveryTotal ? 1 : null,
            'merchant_shipping_amount' => $withDeliveryTotal ? '0.00' : null,
            'order_total' => $withDeliveryTotal ? number_format(100 * $quantity + 45, 2, '.', '') : null,
            'amount_to_collect' => $withDeliveryTotal ? number_format(100 * $quantity + 45, 2, '.', '') : null,
            'sales_terms_version' => 'v1', 'sales_terms_snapshot' => '{}', 'created_at' => $now]);
        $itemUuid = (string) Str::uuid();
        $db->table('order_items')->insert(['uuid' => $itemUuid, 'revision_id' => $revisionId, 'product_id' => $productId,
            'variant_id' => $variants[0]['id'], 'product_name' => 'Produit', 'variant_name' => 'Noir', 'sku' => $variants[0]['sku'],
            'options_snapshot' => json_encode([['option' => 'Couleur', 'value' => 'Noir']], JSON_THROW_ON_ERROR),
            'quantity' => $quantity, 'catalog_unit_price' => '100.00', 'applied_unit_price' => '100.00',
            'is_price_overridden' => false, 'price_origin' => 1, 'unit_cost_snapshot' => '50.00',
            'line_total' => (string) (100 * $quantity), 'tax_snapshot' => '{}', 'created_at' => $now]);
        $db->table('orders')->where('id', $orderId)->update(['current_revision_id' => $revisionId]);
        DB::connection('tenant')->transaction(fn () => app(OrderStockReservation::class)
            ->reserve($orderId, $revisionId));

        return ['actor_id' => $actor->id, 'category_id' => $categoryId, 'product_id' => $productId,
            'order_id' => $orderId, 'order_uuid' => $orderUuid,
            'revision_id' => $revisionId, 'revision_uuid' => $revisionUuid, 'item_uuid' => $itemUuid,
            'source_variant_id' => $variants[0]['id'], 'source_variant_uuid' => $variants[0]['uuid'],
            'target_variant_id' => $variants[1]['id'], 'target_variant_uuid' => $variants[1]['uuid'],
            'target_sku' => $variants[1]['sku'],
            'quantity' => $quantity];
    });
}

function orderProductReplacementTarget(Tenant $tenant, array $fixture, int $physicalStock = 5): array
{
    return $tenant->run(function () use ($fixture, $physicalStock): array {
        $db = DB::connection('tenant');
        $now = now();
        $suffix = strtolower(Str::random(12));
        $name = 'Pantalon '.$suffix;
        $productId = $db->table('products')->insertGetId([
            'uuid' => (string) Str::uuid(), 'category_id' => $fixture['category_id'], 'name' => $name,
            'slug' => 'pantalon-'.$suffix, 'type' => 1, 'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 2, 'published_at' => $now, 'is_featured' => false, 'indexable' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $sku = 'PANTALON-'.$suffix;
        $uuid = (string) Str::uuid();
        $variantId = $db->table('product_variants')->insertGetId([
            'uuid' => $uuid, 'product_id' => $productId, 'label' => 'Taille M', 'sku' => $sku,
            'combination_signature' => ProductVariant::standardCombinationSignature(), 'sale_price' => '125.00',
            'unit_cost' => '60.00', 'physical_stock' => $physicalStock, 'reserved_stock' => 0,
            'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($physicalStock > 0) {
            $db->table('stock_movements')->insert([
                'uuid' => (string) Str::uuid(), 'variant_id' => $variantId, 'variant_sequence' => 1,
                'type' => 1, 'physical_delta' => $physicalStock, 'reserved_delta' => 0,
                'quarantine_delta' => 0, 'return_received_delta' => 0, 'return_restocked_delta' => 0,
                'return_lost_delta' => 0, 'return_missing_delta' => 0, 'physical_before' => 0,
                'physical_after' => $physicalStock, 'reserved_before' => 0, 'reserved_after' => 0,
                'quarantine_before' => 0, 'quarantine_after' => 0, 'unit_cost_snapshot' => '60.00',
                'loss_amount' => '0.00', 'operation_key' => 'opening:'.$sku,
                'correlation_id' => (string) Str::uuid(), 'created_at' => $now,
            ]);
        }

        return ['product_id' => $productId, 'product_uuid' => $db->table('products')->where('id', $productId)->value('uuid'),
            'product_name' => $name, 'variant_id' => $variantId, 'variant_uuid' => $uuid, 'sku' => $sku,
            'physical_stock' => $physicalStock];
    });
}

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->fixture = orderVariantChangeFixture($this->tenant);
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('a variant change writes a new revision and transfers its reservation without changing physical stock', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($data['actor_id']);
        auth('tenant')->setUser($actor);
        $request = Request::create('/admin/orders/'.$data['order_uuid']);
        $request->setUserResolver(fn (string $guard = 'tenant'): ?TenantUser => $guard === 'tenant' ? $actor : null);
        $page = app(OrderController::class)->show($request, $data['order_uuid'], app(PickupPointCatalog::class),
            app(CustomerShippingRates::class));
        expect($page->getContent())->toContain('Changer la variante')->toContain($data['item_uuid']);
        app(OrderVariantChange::class)->change($actor, $data['order_uuid'], 1, $data['revision_uuid'],
            $data['item_uuid'], $data['target_variant_uuid']);

        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $item = $db->table('order_items')->where('revision_id', $order->current_revision_id)->first();
        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        $history = $db->table('order_history')->where('order_id', $order->id)->where('action', 'variant_changed')->sole();
        expect((int) $order->lock_version)->toBe(2)
            ->and($db->table('order_revisions')->where('order_id', $order->id)->count())->toBe(2)
            ->and((int) $item->variant_id)->toBe($data['target_variant_id'])
            ->and($item->variant_name)->toBe('Bleu')->and($item->sku)->toBe($data['target_sku'])
            ->and(json_decode($item->options_snapshot, true)[0]['value'])->toBe('Bleu')
            ->and($revision->recipient_first_name)->toBe('Original')
            ->and($revision->recipient_last_name)->toBe('Client')
            ->and($revision->phone)->toBe('+213555000000')
            ->and((string) $revision->applied_subtotal)->toBe('100.00')
            ->and((int) $db->table('orders')->where('id', $order->id)->value('current_revision_id'))->not->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('physical_stock'))->toBe(5)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('physical_stock'))->toBe(5)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('reserved_stock'))->toBe(1)
            ->and((int) $db->table('stock_movements')->where('variant_id', $data['source_variant_id'])->sum('physical_delta'))->toBe(5)
            ->and((int) $db->table('stock_movements')->where('variant_id', $data['target_variant_id'])->sum('physical_delta'))->toBe(5)
            ->and($history->actor_id)->toBe($actor->id)
            ->and(json_decode($history->changes, true)['to_variant_uuid'])->toBe($data['target_variant_uuid']);
    });
});

test('replacing a product creates a revision and transfers stock while keeping the quoted order values', function (): void {
    $target = orderProductReplacementTarget($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($target): void {
        $data = $this->fixture;
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($data['actor_id']);
        auth('tenant')->setUser($actor);
        $request = Request::create('/admin/orders/'.$data['order_uuid']);
        $request->setUserResolver(fn (string $guard = 'tenant'): ?TenantUser => $guard === 'tenant' ? $actor : null);
        $page = app(OrderController::class)->show($request, $data['order_uuid'], app(PickupPointCatalog::class),
            app(CustomerShippingRates::class));
        expect($page->getContent())->toContain('Remplacer le produit')->toContain($target['product_name']);
        app(OrderVariantChange::class)->replaceProduct($actor, $data['order_uuid'], 1, $data['revision_uuid'],
            $data['item_uuid'], $target['variant_uuid']);

        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $item = $db->table('order_items')->where('revision_id', $order->current_revision_id)->first();
        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        $history = $db->table('order_history')->where('order_id', $order->id)->where('action', 'product_replaced')->sole();
        expect((int) $db->table('order_revisions')->where('order_id', $order->id)->count())->toBe(2)
            ->and((int) $item->product_id)->toBe($target['product_id'])
            ->and($item->product_name)->toBe($target['product_name'])
            ->and((int) $item->variant_id)->toBe($target['variant_id'])
            ->and($item->variant_name)->toBe('Taille M')->and($item->sku)->toBe($target['sku'])
            ->and($item->sales_page_id)->toBeNull()
            ->and((string) $item->applied_unit_price)->toBe('100.00')
            ->and((string) $item->line_total)->toBe('100.00')
            ->and($revision->recipient_first_name)->toBe('Original')
            ->and($revision->phone)->toBe('+213555000000')
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $target['variant_id'])->value('reserved_stock'))->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $target['variant_id'])->value('physical_stock'))->toBe(5)
            ->and($history->actor_id)->toBe($actor->id)
            ->and(json_decode($history->changes, true)['to_product_uuid'])->toBe($target['product_uuid']);
    });
});

test('only one of two concurrent product replacements can reserve the order', function (): void {
    $data = $this->fixture;
    $firstTarget = orderProductReplacementTarget($this->tenant, $data);
    $secondTarget = orderProductReplacementTarget($this->tenant, $data);
    $central = DB::connection('mysql')->getDatabaseName();
    $worker = base_path('tests/Support/OrderVariantChangeWorker.php');
    $firstInput = new InputStream;
    $shared = [$central, (string) $this->tenant->getTenantKey(), (string) $data['actor_id'], $data['order_uuid'],
        $data['revision_uuid'], $data['item_uuid']];
    $first = new Process([PHP_BINARY, $worker, ...$shared, $firstTarget['variant_uuid'], '1', 'product']);
    $second = new Process([PHP_BINARY, $worker, ...$shared, $secondTarget['variant_uuid'], '0', 'product']);
    $first->setInput($firstInput)->setTimeout(45)->start();
    try {
        $firstOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($firstOutput, "changed\n") && $first->isRunning() && microtime(true) < $deadline) {
            $firstOutput .= $first->getIncrementalOutput();
            usleep(50000);
        }
        expect($firstOutput)->toContain("changed\n");
        $second->setTimeout(45)->start();
        $secondOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($secondOutput, "started\n") && $second->isRunning() && microtime(true) < $deadline) {
            $secondOutput .= $second->getIncrementalOutput();
            usleep(50000);
        }
        expect($secondOutput)->toContain("started\n");
        usleep(300000);
        expect($second->isRunning())->toBeTrue();
        $firstInput->write("commit\n");
        $firstInput->close();
        $first->wait();
        $second->wait();
        expect($first->getExitCode())->toBe(0)
            ->and($second->getExitCode())->toBe(2)
            ->and($second->getOutput())->toContain('stale');
    } finally {
        if ($first->isRunning()) {
            $first->stop(1);
        }
        if ($second->isRunning()) {
            $second->stop(1);
        }
    }
    $this->tenant->run(function () use ($data, $firstTarget, $secondTarget): void {
        $db = DB::connection('tenant');
        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $item = $db->table('order_items')->where('revision_id', $order->current_revision_id)->first();
        expect((int) $db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2)
            ->and((int) $item->variant_id)->toBe($firstTarget['variant_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $firstTarget['variant_id'])->value('reserved_stock'))->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $secondTarget['variant_id'])->value('reserved_stock'))->toBe(0);
    });
});

test('a product replacement with insufficient stock keeps the original reservation and revision', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 2, 5);
    $target = orderProductReplacementTarget($this->tenant, $data, 1);
    $this->tenant->run(function () use ($data, $target): void {
        $db = DB::connection('tenant');
        expect(fn () => app(OrderVariantChange::class)->replaceProduct(TenantUser::findOrFail($data['actor_id']),
            $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], $target['variant_uuid']))
            ->toThrow(ValidationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $target['variant_id'])->value('reserved_stock'))->toBe(0)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(1);
    });
});

test('out of stock target keeps the original revision and reservation intact', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 1, 0);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        expect(fn () => app(OrderVariantChange::class)->change(TenantUser::findOrFail($data['actor_id']),
            $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], $data['target_variant_uuid']))
            ->toThrow(ValidationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(1)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(1)
            ->and($db->table('stock_movements')->where('variant_id', $data['source_variant_id'])->count())->toBe(2);
    });
});

test('insufficient target quantity rolls back the release of the old reservation', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 2, 1);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        expect(fn () => app(OrderVariantChange::class)->change(TenantUser::findOrFail($data['actor_id']),
            $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], $data['target_variant_uuid']))
            ->toThrow(ValidationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(1);
    });
});

test('a repeated submission with the same version cannot create a second reservation', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $actor = TenantUser::findOrFail($data['actor_id']);
        $service = app(OrderVariantChange::class);
        $service->change($actor, $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], $data['target_variant_uuid']);
        expect(fn () => $service->change($actor, $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], $data['target_variant_uuid']))
            ->toThrow(ValidationException::class);
        expect(DB::connection('tenant')->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2)
            ->and((int) DB::connection('tenant')->table('product_variants')->where('id', $data['target_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('simultaneous variant changes serialize and the stale request is refused', function (): void {
    $data = $this->fixture;
    $central = DB::connection('mysql')->getDatabaseName();
    $worker = base_path('tests/Support/OrderVariantChangeWorker.php');
    $firstInput = new InputStream;
    $arguments = [$central, (string) $this->tenant->getTenantKey(), (string) $data['actor_id'], $data['order_uuid'],
        $data['revision_uuid'], $data['item_uuid'], $data['target_variant_uuid'], '1'];
    $first = new Process([PHP_BINARY, $worker, ...$arguments]);
    $second = new Process([PHP_BINARY, $worker, $central, (string) $this->tenant->getTenantKey(), (string) $data['actor_id'],
        $data['order_uuid'], $data['revision_uuid'], $data['item_uuid'], $data['source_variant_uuid'], '0']);
    $first->setInput($firstInput)->setTimeout(45)->start();
    try {
        $firstOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($firstOutput, "changed\n") && $first->isRunning() && microtime(true) < $deadline) {
            $firstOutput .= $first->getIncrementalOutput();
            usleep(50000);
        }
        expect($firstOutput)->toContain("changed\n");
        $second->setTimeout(45)->start();
        $secondOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($secondOutput, "started\n") && $second->isRunning() && microtime(true) < $deadline) {
            $secondOutput .= $second->getIncrementalOutput();
            usleep(50000);
        }
        expect($secondOutput)->toContain("started\n");
        usleep(300000);
        expect($second->isRunning())->toBeTrue();
        $firstInput->write("commit\n");
        $firstInput->close();
        $first->wait();
        $second->wait();
        expect($first->getExitCode())->toBe(0)
            ->and($second->getExitCode())->toBe(2)
            ->and($second->getOutput())->toContain('stale');
    } finally {
        if ($first->isRunning()) {
            $first->stop(1);
        }
        if ($second->isRunning()) {
            $second->stop(1);
        }
    }
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        expect($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('reserved_stock'))->toBe(1)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0);
    });
});

test('the changed variant reservation is released by a later cancellation', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $actor = TenantUser::findOrFail($data['actor_id']);
        app(OrderVariantChange::class)->change($actor, $data['order_uuid'], 1, $data['revision_uuid'],
            $data['item_uuid'], $data['target_variant_uuid']);
        app(OrderCancellation::class)->cancel($actor, $data['order_uuid'], 2, 'Commande annulée après changement de variante.');
        $db = DB::connection('tenant');
        expect((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $data['target_variant_id'])->value('physical_stock'))->toBe(5)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'variant_changed')->count())->toBe(1)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'cancelled')->count())->toBe(1);
    });
});

test('changing quantity transfers only the reservation and records a new revision', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 2, 5, true);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        app(OrderVariantChange::class)->changeQuantity(TenantUser::findOrFail($data['actor_id']),
            $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], 4);
        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $item = $db->table('order_items')->where('revision_id', $order->current_revision_id)->first();
        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        expect((int) $item->quantity)->toBe(4)
            ->and((float) $item->line_total)->toBe(400.0)
            ->and((float) $revision->catalog_subtotal)->toBe(400.0)
            ->and((float) $revision->applied_subtotal)->toBe(400.0)
            ->and((float) $revision->order_total)->toBe(445.0)
            ->and((float) $revision->amount_to_collect)->toBe(445.0)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('physical_stock'))->toBe(5)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(4)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'quantity_changed')->count())->toBe(1)
            ->and((int) $db->table('stock_movements')->where('variant_id', $data['source_variant_id'])->sum('physical_delta'))->toBe(5);
    });
});

test('insufficient quantity keeps the previous revision and reservation intact', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 5, 5);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        expect(fn () => app(OrderVariantChange::class)->changeQuantity(TenantUser::findOrFail($data['actor_id']),
            $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], 6))
            ->toThrow(ValidationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(5)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('physical_stock'))->toBe(5)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(1);
    });
});

test('replaying a quantity submission cannot create another revision or reservation', function (): void {
    $data = orderVariantChangeFixture($this->tenant);
    $this->tenant->run(function () use ($data): void {
        $actor = TenantUser::findOrFail($data['actor_id']);
        $service = app(OrderVariantChange::class);
        $service->changeQuantity($actor, $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], 2);
        expect(fn () => $service->changeQuantity($actor, $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], 3))
            ->toThrow(ValidationException::class);
        $db = DB::connection('tenant');
        expect($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(2);
    });
});

test('quantity changes are refused after their dedicated permission is revoked', function (): void {
    $data = orderVariantChangeFixture($this->tenant);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($data['actor_id']);
        $permission = Permission::where('name', 'shop.orders.items.quantity.update')->firstOrFail();
        $db->table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $actor->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(fn () => app(OrderVariantChange::class)->changeQuantity($actor, $data['order_uuid'], 1,
            $data['revision_uuid'], $data['item_uuid'], 2))->toThrow(AuthorizationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('simultaneous quantity changes serialize and the stale reservation is refused', function (): void {
    $data = orderVariantChangeFixture($this->tenant);
    $central = DB::connection('mysql')->getDatabaseName();
    $worker = base_path('tests/Support/OrderVariantChangeWorker.php');
    $firstInput = new InputStream;
    $arguments = [$central, (string) $this->tenant->getTenantKey(), (string) $data['actor_id'], $data['order_uuid'],
        $data['revision_uuid'], $data['item_uuid'], '-', '1', 'quantity', '2'];
    $first = new Process([PHP_BINARY, $worker, ...$arguments]);
    $second = new Process([PHP_BINARY, $worker, $central, (string) $this->tenant->getTenantKey(), (string) $data['actor_id'],
        $data['order_uuid'], $data['revision_uuid'], $data['item_uuid'], '-', '0', 'quantity', '3']);
    $first->setInput($firstInput)->setTimeout(45)->start();
    try {
        $firstOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($firstOutput, "changed\n") && $first->isRunning() && microtime(true) < $deadline) {
            $firstOutput .= $first->getIncrementalOutput();
            usleep(50000);
        }
        expect($firstOutput)->toContain("changed\n");
        $second->setTimeout(45)->start();
        $secondOutput = '';
        $deadline = microtime(true) + 20;
        while (! str_contains($secondOutput, "started\n") && $second->isRunning() && microtime(true) < $deadline) {
            $secondOutput .= $second->getIncrementalOutput();
            usleep(50000);
        }
        expect($secondOutput)->toContain("started\n");
        usleep(300000);
        expect($second->isRunning())->toBeTrue();
        $firstInput->write("commit\n");
        $firstInput->close();
        $first->wait();
        $second->wait();
        expect($first->getExitCode())->toBe(0)
            ->and($second->getExitCode())->toBe(2)
            ->and($second->getOutput())->toContain('stale');
    } finally {
        if ($first->isRunning()) {
            $first->stop(1);
        }
        if ($second->isRunning()) {
            $second->stop(1);
        }
    }
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $item = $db->table('order_items')->where('revision_id', $order->current_revision_id)->first();
        expect((int) $item->quantity)->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(2)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('physical_stock'))->toBe(5)
            ->and($db->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(2);
    });
});

test('a later cancellation releases the updated quantity reservation exactly once', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $actor = TenantUser::findOrFail($data['actor_id']);
        app(OrderVariantChange::class)->changeQuantity($actor, $data['order_uuid'], 1, $data['revision_uuid'], $data['item_uuid'], 3);
        app(OrderCancellation::class)->cancel($actor, $data['order_uuid'], 2, 'Commande annulée après modification de quantité.');
        $db = DB::connection('tenant');
        expect((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(0)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('physical_stock'))->toBe(5)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'quantity_changed')->count())->toBe(1)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'cancelled')->count())->toBe(1);
    });
});

test('a negotiated price creates an immutable order snapshot and recalculates totals without changing the catalog', function (): void {
    $data = orderVariantChangeFixture($this->tenant, 2, 5, true);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        app(OrderVariantChange::class)->changePrice(TenantUser::findOrFail($data['actor_id']), $data['order_uuid'], 1,
            $data['revision_uuid'], $data['item_uuid'], '80.00', 'Prix convenu avec le client.');
        $order = $db->table('orders')->where('id', $data['order_id'])->first();
        $current = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        $currentItem = $db->table('order_items')->where('revision_id', $current->id)->first();
        $previous = $db->table('order_revisions')->where('id', $data['revision_id'])->first();
        $previousItem = $db->table('order_items')->where('revision_id', $previous->id)->first();
        expect((float) $currentItem->catalog_unit_price)->toBe(100.0)
            ->and((float) $currentItem->applied_unit_price)->toBe(80.0)
            ->and((int) $currentItem->quantity)->toBe(2)
            ->and((float) $currentItem->line_total)->toBe(160.0)
            ->and((bool) $currentItem->is_price_overridden)->toBeTrue()
            ->and($currentItem->price_change_reason)->toBe('Prix convenu avec le client.')
            ->and((int) $currentItem->price_origin)->toBe(3)
            ->and($currentItem->promotion_id)->toBeNull()
            ->and((float) $current->catalog_subtotal)->toBe(200.0)
            ->and((float) $current->applied_subtotal)->toBe(160.0)
            ->and((float) $current->order_total)->toBe(205.0)
            ->and((float) $current->amount_to_collect)->toBe(205.0)
            ->and((float) $previousItem->applied_unit_price)->toBe(100.0)
            ->and((float) $previous->order_total)->toBe(245.0)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('sale_price'))->toBe(100)
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(2)
            ->and($db->table('order_history')->where('order_id', $data['order_id'])->where('action', 'price_negotiated')->count())->toBe(1);
    });
});

test('a negotiated price requires a valid amount and a reason', function (): void {
    $data = orderVariantChangeFixture($this->tenant);
    $this->tenant->run(function () use ($data): void {
        $actor = TenantUser::findOrFail($data['actor_id']);
        foreach ([['1.999', 'Motif'], ['100.00', ' '], ['1000000.00', 'Motif']] as [$price, $reason]) {
            expect(fn () => app(OrderVariantChange::class)->changePrice($actor, $data['order_uuid'], 1,
                $data['revision_uuid'], $data['item_uuid'], $price, $reason))->toThrow(ValidationException::class);
        }
        expect(DB::connection('tenant')->table('order_revisions')->where('order_id', $data['order_id'])->count())->toBe(1)
            ->and((int) DB::connection('tenant')->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('negotiated price changes are refused after their dedicated permission is revoked', function (): void {
    $data = orderVariantChangeFixture($this->tenant);
    $this->tenant->run(function () use ($data): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($data['actor_id']);
        $permission = Permission::where('name', 'shop.orders.items.price.update')->firstOrFail();
        $db->table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $actor->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(fn () => app(OrderVariantChange::class)->changePrice($actor, $data['order_uuid'], 1,
            $data['revision_uuid'], $data['item_uuid'], '80.00', 'Prix convenu avec le client.'))
            ->toThrow(AuthorizationException::class);
        expect((int) $db->table('orders')->where('id', $data['order_id'])->value('current_revision_id'))->toBe($data['revision_id'])
            ->and((int) $db->table('product_variants')->where('id', $data['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('the service refuses the change after its dedicated permission is revoked', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($data['actor_id']);
        $permission = Permission::where('name', 'shop.orders.variants.update')->firstOrFail();
        $db->table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $actor->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(fn () => app(OrderVariantChange::class)->change($actor, $data['order_uuid'], 1, $data['revision_uuid'],
            $data['item_uuid'], $data['target_variant_uuid']))->toThrow(AuthorizationException::class);
    });
});

test('variant editing is hidden when consulting an older revision', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $actor = TenantUser::findOrFail($data['actor_id']);
        app(OrderVariantChange::class)->change($actor, $data['order_uuid'], 1, $data['revision_uuid'],
            $data['item_uuid'], $data['target_variant_uuid']);
        auth('tenant')->setUser($actor);
        $request = Request::create('/admin/orders/'.$data['order_uuid'], 'GET', ['revision' => $data['revision_uuid']]);
        $request->setUserResolver(fn (string $guard = 'tenant'): ?TenantUser => $guard === 'tenant' ? $actor : null);
        $page = app(OrderController::class)->show($request, $data['order_uuid'], app(PickupPointCatalog::class),
            app(CustomerShippingRates::class));
        expect($page->getContent())->toContain('Version 1')->not->toContain('Changer la variante')->not->toContain('name="quantity"');
    });
});

test('the current pending order exposes a quantity form only through its protected route', function (): void {
    $this->tenant->run(function (): void {
        $data = $this->fixture;
        $actor = TenantUser::findOrFail($data['actor_id']);
        auth('tenant')->setUser($actor);
        $request = Request::create('/admin/orders/'.$data['order_uuid'], 'GET');
        $request->setUserResolver(fn (string $guard = 'tenant'): ?TenantUser => $guard === 'tenant' ? $actor : null);
        $page = app(OrderController::class)->show($request, $data['order_uuid'], app(PickupPointCatalog::class),
            app(CustomerShippingRates::class));
        $route = Route::getRoutes()->getByName('tenant.admin.orders.items.quantity');
        expect($page->getContent())->toContain('name="quantity"')->toContain('name="unit_price"')
            ->and(Route::has('tenant.admin.orders.items.quantity'))->toBeTrue()
            ->and(Route::has('tenant.admin.orders.items.price'))->toBeTrue()
            ->and($route?->methods())->toContain('POST')
            ->and($route?->gatherMiddleware())->toContain('auth:tenant');
    });
});

test('an order UUID from another tenant cannot be changed', function (): void {
    $foreign = $this->fixture;
    $otherTenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $other = orderVariantChangeFixture($otherTenant);
    $otherTenant->run(function () use ($foreign, $other): void {
        expect(fn () => app(OrderVariantChange::class)->change(TenantUser::findOrFail($other['actor_id']),
            $foreign['order_uuid'], 1, $foreign['revision_uuid'], $foreign['item_uuid'], $foreign['target_variant_uuid']))
            ->toThrow(NotFoundHttpException::class);
    });
});

function grantPrivateCourierFixturePermissions(TenantUser $actor): void
{
    $now = now();
    $db = DB::connection('tenant');
    foreach (['shop.delivery.providers.manage', 'shop.team.memberships.update', 'shop.orders.confirm', 'shop.orders.delivery.assign',
        'shop.orders.delivery.correct', 'shop.orders.cancel'] as $code) {
        $permission = Permission::firstOrCreate(['name' => $code, 'guard_name' => 'tenant'], ['label' => $code]);
        $db->table('model_has_permissions')->updateOrInsert([
            'permission_id' => $permission->id, 'model_type' => $actor->getMorphClass(), 'model_id' => $actor->id,
        ], ['assigned_at' => $now, 'expires_at' => $now->copy()->addYear()]);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function privateCourierOrder(Tenant $tenant, array $fixture): array
{
    return $tenant->run(function () use ($fixture): array {
        $actor = TenantUser::findOrFail($fixture['actor_id']);
        grantPrivateCourierFixturePermissions($actor);
        $provider = app(PrivateCourierManagement::class)->add($actor, $actor->uuid);
        app(OrderConfirmation::class)->defineDelivery($actor, $fixture['order_uuid'], 1, $fixture['revision_uuid'], [
            'delivery_source' => 'private_courier', 'private_courier_uuid' => $provider->uuid,
            'delivery_mode' => 1, 'address' => 'Adresse client', 'customer_shipping_fee' => '125.00',
        ]);
        $db = DB::connection('tenant');
        $order = $db->table('orders')->where('uuid', $fixture['order_uuid'])->first();
        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        app(OrderConfirmation::class)->confirm($actor, $fixture['order_uuid'], (int) $order->lock_version, $revision->uuid);
        $order = $db->table('orders')->where('uuid', $fixture['order_uuid'])->first();
        app(PrivateCourierDelivery::class)->assign($actor, $fixture['order_uuid'], (int) $order->lock_version,
            $revision->uuid, $provider->uuid);

        return ['actor_id' => $actor->id, 'provider_uuid' => $provider->uuid, 'revision_uuid' => $revision->uuid,
            'shipment_uuid' => $db->table('shipments')->where('order_id', $order->id)->value('uuid')];
    });
}

test('private delivery records the negotiated fee and makes assignment idempotent', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $revision = $db->table('order_revisions')->where('uuid', $prepared['revision_uuid'])->first();
        $events = $db->table('shipment_events')->where('shipment_id', $shipment->id)->count();
        app(PrivateCourierDelivery::class)->assign(TenantUser::findOrFail($prepared['actor_id']),
            $this->fixture['order_uuid'], 3, $prepared['revision_uuid'], $prepared['provider_uuid']);
        expect((int) $shipment->status)->toBe(1)
            ->and($shipment->estimated_cost)->toBeNull()
            ->and((string) $revision->customer_shipping_fee)->toBe('125.00')
            ->and((string) $revision->amount_to_collect)->toBe('225.00')
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)->count())->toBe($events);
    });
});

test('merchant order list filters the delivery mode, parcel status and assigned courier', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $request = Request::create('/admin/orders', 'GET', [
            'status' => 2, 'shipment_status' => 1, 'delivery_mode' => 1, 'provider_uuid' => $prepared['provider_uuid'],
        ]);
        $request->setUserResolver(static fn (?string $guard = null): TenantUser => $actor);
        $response = app(OrderController::class)->index($request);
        $viewData = $response->getOriginalContent()->getData();
        $orders = $viewData['orders'];

        expect($orders->total())->toBe(1)
            ->and($orders->items()[0]->uuid)->toBe($this->fixture['order_uuid'])
            ->and($viewData['providerOptions']->pluck('uuid'))->toContain($prepared['provider_uuid']);

        $request = Request::create('/admin/orders', 'GET', [
            'shipment_status' => 6, 'delivery_mode' => 1, 'provider_uuid' => $prepared['provider_uuid'],
        ]);
        $request->setUserResolver(static fn (?string $guard = null): TenantUser => $actor);
        expect(app(OrderController::class)->index($request)->getOriginalContent()->getData()['orders']->total())->toBe(0);
    });
});

test('only the assigned courier can progress a parcel and a failure needs its cause', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $db = DB::connection('tenant');
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $service = app(PrivateCourierDelivery::class);
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'accept', 'expected_state' => $service->state($shipment)]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        expect((int) $shipment->status)->toBe(2);
        expect(fn () => $service->courierTransition($actor, $shipment->uuid, [
            'action' => 'failed', 'expected_state' => $service->state($shipment),
        ]))->toThrow(ValidationException::class);
        $service->courierTransition($actor, $shipment->uuid, [
            'action' => 'failed', 'expected_state' => $service->state($shipment), 'reason' => 'Client absent',
        ]);
        expect((int) $db->table('shipments')->where('id', $shipment->id)->value('status'))->toBe(11)
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)->where('event_type', 'courier_failed')->sole()->reason)
            ->toBe('Client absent');
    });
});

test('a courier refusal requires a cause and leaves the parcel available for merchant reassignment', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $service = app(PrivateCourierDelivery::class);
        expect(fn () => $service->courierTransition($actor, $shipment->uuid, [
            'action' => 'decline', 'expected_state' => $service->state($shipment),
        ]))->toThrow(ValidationException::class);
        $service->courierTransition($actor, $shipment->uuid, [
            'action' => 'decline', 'reason' => 'Client absent', 'expected_state' => $service->state($shipment),
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        expect((int) $shipment->status)->toBe(1)
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)
                ->where('event_type', 'courier_decline')->sole()->reason)->toBe('Client absent');

        $newCourier = TenantUser::factory()->create(['status' => 1, 'membership_status' => 1,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $nextProvider = app(PrivateCourierManagement::class)->add($actor, $newCourier->uuid);
        app(PrivateCourierDelivery::class)->assign($actor, $this->fixture['order_uuid'], 3,
            $prepared['revision_uuid'], $nextProvider->uuid);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();

        expect((int) $shipment->provider_id)->toBe((int) $nextProvider->id)
            ->and((int) $db->table('shipments')->where('order_id', $this->fixture['order_id'])->count())->toBe(1)
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)
                ->where('event_type', 'private_courier_reassigned')->exists())->toBeTrue();
    });
});

test('another tenant account cannot update the private courier shipment and active parcels prevent access removal', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $service = app(PrivateCourierDelivery::class);
        $other = TenantUser::factory()->create(['status' => 1, 'membership_status' => 1,
            'joined_at' => now(), 'email_verified_at' => now()]);
        expect(fn () => $service->courierTransition($other, $shipment->uuid, [
            'action' => 'accept', 'expected_state' => $service->state($shipment),
        ]))->toThrow(HttpException::class);
        $provider = ShippingProvider::where('uuid', $prepared['provider_uuid'])->firstOrFail();
        $management = app(PrivateCourierManagement::class);
        expect(fn () => $management->update(TenantUser::findOrFail($prepared['actor_id']), $provider, [
            'action' => 'remove', 'expected_state' => $management->state($provider),
        ]))->toThrow(ValidationException::class);
        expect(fn () => $management->update(TenantUser::findOrFail($prepared['actor_id']), $provider, [
            'action' => 'toggle', 'expected_state' => $management->state($provider), 'is_active' => false,
        ]))->toThrow(ValidationException::class);
        expect(fn () => app(OrderCancellation::class)->cancel(TenantUser::findOrFail($prepared['actor_id']),
            $this->fixture['order_uuid'], 3, 'Annulation'))->toThrow(ValidationException::class)
            ->and((int) $db->table('product_variants')->where('id', $this->fixture['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('merchant can delete a private courier and revoke member access while preserving history', function (): void {
    $this->tenant->run(function (): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::factory()->create(['status' => 1, 'membership_status' => 1,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $courier = TenantUser::factory()->create(['status' => 1, 'membership_status' => 1,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $db->table('sessions')->insert([
            'id' => Str::random(40), 'user_id' => $courier->id, 'payload' => 'test', 'last_activity' => now()->timestamp,
        ]);
        $management = app(PrivateCourierManagement::class);
        grantPrivateCourierFixturePermissions($actor);
        $provider = $management->add($actor, $courier->uuid);
        $providerUuid = $provider->uuid;

        $management->update($actor, $provider, [
            'action' => 'remove',
            'expected_state' => $management->state($provider),
        ]);

        $removed = ShippingProvider::withTrashed()->where('uuid', $providerUuid)->firstOrFail();
        $archivedCourier = TenantUser::withTrashed()->whereKey($courier->id)->firstOrFail();
        expect($removed->trashed())->toBeTrue()
            ->and($removed->is_active)->toBeFalse()
            ->and($archivedCourier->trashed())->toBeTrue()
            ->and($archivedCourier->status)->toBe(StatusEnum::DELETED)
            ->and($archivedCourier->membership_status)->toBe(MembershipStatusEnum::REVOKED)
            ->and($db->table('sessions')->where('user_id', $courier->id)->exists())->toBeFalse()
            ->and(Activity::forSubject($removed)->where('event', 'private_courier_access_removed')->exists())->toBeTrue();
    });
});

test('deleting the owner courier profile does not archive the shop owner', function (): void {
    $this->tenant->run(function (): void {
        $owner = TenantUser::where('central_user_uuid', tenant()->owner->uuid)->firstOrFail();
        grantPrivateCourierFixturePermissions($owner);
        $management = app(PrivateCourierManagement::class);
        $provider = $management->add($owner, $owner->uuid);

        $management->update($owner, $provider, [
            'action' => 'remove',
            'expected_state' => $management->state($provider),
        ]);

        expect(TenantUser::whereKey($owner->id)->exists())->toBeTrue()
            ->and($owner->fresh()->status)->toBe(StatusEnum::ACTIVE)
            ->and(ShippingProvider::withTrashed()->whereKey($provider->id)->firstOrFail()->trashed())->toBeTrue();
    });
});

test('courier workspace exposes only the shipment currently assigned to the signed in courier', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $nextCourier = TenantUser::factory()->create(['status' => 1, 'membership_status' => 1,
            'joined_at' => now(), 'email_verified_at' => now()]);
        grantPrivateCourierFixturePermissions($actor);
        $provider = app(PrivateCourierManagement::class)->add($actor, $nextCourier->uuid);
        $order = $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->first();
        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        app(PrivateCourierDelivery::class)->assign($actor, $this->fixture['order_uuid'], (int) $order->lock_version,
            $revision->uuid, $provider->uuid);

        $controller = app(CourierWorkspaceController::class);
        $oldCourierRequest = Request::create('/livreur');
        $oldCourierRequest->setUserResolver(static fn (?string $guard = null): TenantUser => $actor);
        expect(fn () => $controller->show($oldCourierRequest, $prepared['shipment_uuid'], app(PrivateCourierDelivery::class)))
            ->toThrow(NotFoundHttpException::class);
        $newCourierRequest = Request::create('/livreur');
        $newCourierRequest->setUserResolver(static fn (?string $guard = null): TenantUser => $nextCourier);
        $response = $controller->show($newCourierRequest, $prepared['shipment_uuid'], app(PrivateCourierDelivery::class));
        $viewData = $response->getOriginalContent()->getData();
        $options = json_decode($viewData['items']->first()->options_snapshot, true, flags: JSON_THROW_ON_ERROR);

        $cacheControl = $response->headers->get('Cache-Control');
        expect(str_contains($cacheControl, 'private'))->toBeTrue()
            ->and(str_contains($cacheControl, 'no-store'))->toBeTrue()
            ->and($viewData['record']->uuid)->toBe($prepared['shipment_uuid'])
            ->and($viewData['items']->first()->variant_name)->toBe('Noir')
            ->and($options)->toBeArray()->not->toBeEmpty();
    });
});

test('delivery progress is reflected in the order view without mutating commercial order state', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $delivery = app(PrivateCourierDelivery::class);
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        foreach (['accept', 'start', 'delivered'] as $action) {
            $delivery->courierTransition($actor, $shipment->uuid, [
                'action' => $action, 'expected_state' => $delivery->state($shipment),
            ]);
            $shipment = $db->table('shipments')->where('id', $shipment->id)->first();
        }
        $request = Request::create('/admin/orders');
        $request->setUserResolver(static fn (?string $guard = null): TenantUser => $actor);
        $response = app(OrderController::class)->index($request);
        $orderRow = $response->getOriginalContent()->getData()['orders']->first();

        expect((int) $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->value('commercial_status'))->toBe(2)
            ->and((int) $shipment->status)->toBe(6)
            ->and(OrderLabels::orderStatus(
                $orderRow->commercial_status, $orderRow->shipment_status, (bool) $orderRow->cancelled_at,
            ))->toBe('Livrée');
    });
});

test('a returned private parcel can be retried once without releasing reserved stock', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $service = app(PrivateCourierDelivery::class);
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'accept', 'expected_state' => $service->state($shipment)]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'start', 'expected_state' => $service->state($shipment)]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'failed', 'expected_state' => $service->state($shipment), 'reason' => 'Client absent']);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $version = (int) $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->value('lock_version');
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'return', 'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        expect((int) $shipment->status)->toBe(7);
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'returned', 'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        expect((int) $shipment->status)->toBe(8)
            ->and((int) $db->table('product_variants')->where('id', $this->fixture['source_variant_id'])->value('reserved_stock'))->toBe(1);
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'retry', 'courier_uuid' => $prepared['provider_uuid'],
            'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        expect((int) $shipment->status)->toBe(1)
            ->and($db->table('shipments')->where('order_id', $this->fixture['order_id'])->count())->toBe(1)
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)->where('event_type', 'merchant_delivery_retry')->exists())->toBeTrue()
            ->and((int) $db->table('product_variants')->where('id', $this->fixture['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('a physically returned order can be reopened, repriced and reassigned on a new revision', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $service = app(PrivateCourierDelivery::class);
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        foreach ([['accept', null], ['start', null], ['failed', 'Client absent']] as [$action, $reason]) {
            $input = ['action' => $action, 'expected_state' => $service->state($shipment)];
            if ($reason ?? null) {
                $input['reason'] = $reason;
            }
            $service->courierTransition($actor, $shipment->uuid, $input);
            $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        }
        $version = (int) $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->value('lock_version');
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'return', 'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'returned', 'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'reopen', 'reason' => 'Le client confirme la commande avec un prix ajusté.',
            'expected_state' => $service->state($shipment), 'expected_version' => $version,
        ]);
        $order = $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->first();
        expect((int) $order->commercial_status)->toBe(1)->and($order->confirmed_revision_id)->toBeNull()
            ->and($order->validated_at)->toBeNull()->and((int) $order->lock_version)->toBe($version + 1)
            ->and((int) $shipment->status)->toBe(8);

        $revision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        $itemUuid = $db->table('order_items')->where('revision_id', $revision->id)->value('uuid');
        app(OrderVariantChange::class)->changePrice($actor, $this->fixture['order_uuid'], (int) $order->lock_version,
            $revision->uuid, $itemUuid, '170.00', 'Prix convenu après retour physique.');
        $order = $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->first();
        $newRevision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        app(OrderConfirmation::class)->defineDelivery($actor, $this->fixture['order_uuid'], (int) $order->lock_version,
            $newRevision->uuid, ['delivery_source' => 'private_courier', 'private_courier_uuid' => $prepared['provider_uuid'],
                'delivery_mode' => 1, 'address' => 'Adresse client', 'customer_shipping_fee' => '125.00']);
        $order = $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->first();
        $newRevision = $db->table('order_revisions')->where('id', $order->current_revision_id)->first();
        app(OrderConfirmation::class)->confirm($actor, $this->fixture['order_uuid'], (int) $order->lock_version, $newRevision->uuid);
        $order = $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->first();
        app(PrivateCourierDelivery::class)->assign($actor, $this->fixture['order_uuid'], (int) $order->lock_version,
            $newRevision->uuid, $prepared['provider_uuid']);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();

        expect((int) $shipment->status)->toBe(1)->and((int) $shipment->shipped_revision_id)->toBe((int) $newRevision->id)
            ->and((string) $shipment->cod_amount)->toBe('295.00')
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)
                ->where('event_type', 'merchant_order_reopened_after_return')->exists())->toBeTrue()
            ->and($db->table('shipment_events')->where('shipment_id', $shipment->id)
                ->where('event_type', 'private_courier_retry_after_revision')->exists())->toBeTrue()
            ->and($db->table('order_history')->where('order_id', $order->id)
                ->where('action', 'reopened_after_return')->exists())->toBeTrue()
            ->and((int) $db->table('product_variants')->where('id', $this->fixture['source_variant_id'])->value('reserved_stock'))->toBe(1);
    });
});

test('merchant delivery correction requires its permission, a reason and a fresh shipment state', function (): void {
    $prepared = privateCourierOrder($this->tenant, $this->fixture);
    $this->tenant->run(function () use ($prepared): void {
        $db = DB::connection('tenant');
        $service = app(PrivateCourierDelivery::class);
        $actor = TenantUser::findOrFail($prepared['actor_id']);
        $shipment = $db->table('shipments')->where('uuid', $prepared['shipment_uuid'])->first();
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'accept', 'expected_state' => $service->state($shipment)]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $service->courierTransition($actor, $shipment->uuid, ['action' => 'start', 'expected_state' => $service->state($shipment)]);
        $shipment = $db->table('shipments')->where('uuid', $shipment->uuid)->first();
        $version = (int) $db->table('orders')->where('uuid', $this->fixture['order_uuid'])->value('lock_version');
        $state = $service->state($shipment);
        expect(fn () => $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'correct_delivered', 'expected_state' => $state, 'expected_version' => $version,
        ]))->toThrow(ValidationException::class);
        $permission = Permission::where('name', 'shop.orders.delivery.correct')->firstOrFail();
        $db->table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $actor->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        expect(fn () => $service->merchantTransition($actor, $this->fixture['order_uuid'], $shipment->uuid, [
            'action' => 'correct_delivered', 'reason' => 'Client confirmé par téléphone',
            'expected_state' => $state, 'expected_version' => $version,
        ]))->toThrow(AuthorizationException::class)
            ->and((int) $db->table('shipments')->where('id', $shipment->id)->value('status'))->toBe(5);
    });
});
