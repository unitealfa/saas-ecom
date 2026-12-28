<?php

use App\Http\Controllers\Tenant\Admin\Orders\OrderController;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Permissions\Permission;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Users\User as TenantUser;
use App\Models\User;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderStockReservation;
use App\Services\Tenant\Orders\OrderVariantChange;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

function orderVariantChangeFixture(Tenant $tenant, int $quantity = 1, int $targetPhysicalStock = 5): array
{
    return $tenant->run(function () use ($quantity, $targetPhysicalStock): array {
        $db = DB::connection('tenant');
        $now = now();
        $suffix = strtolower(Str::random(12));
        $actor = TenantUser::where('central_user_uuid', tenant()->owner->uuid)->firstOrFail();
        $actor->forceFill(['status' => 1, 'membership_status' => 1, 'joined_at' => $now, 'email_verified_at' => $now])->save();
        $db->table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true, 'converted_at' => $now]);
        foreach (['shop.orders.view', 'shop.orders.variants.update', 'shop.orders.cancel'] as $code) {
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
            'customer_shipping_fee' => null, 'shipping_discount' => null, 'shipping_charge_bearer' => null,
            'merchant_shipping_amount' => null, 'order_total' => null, 'amount_to_collect' => null,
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

        return ['actor_id' => $actor->id, 'order_id' => $orderId, 'order_uuid' => $orderUuid,
            'revision_id' => $revisionId, 'revision_uuid' => $revisionUuid, 'item_uuid' => $itemUuid,
            'source_variant_id' => $variants[0]['id'], 'source_variant_uuid' => $variants[0]['uuid'],
            'target_variant_id' => $variants[1]['id'], 'target_variant_uuid' => $variants[1]['uuid'],
            'target_sku' => $variants[1]['sku'],
            'quantity' => $quantity];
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
        expect($page->getContent())->toContain('Version 1')->not->toContain('Changer la variante');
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
