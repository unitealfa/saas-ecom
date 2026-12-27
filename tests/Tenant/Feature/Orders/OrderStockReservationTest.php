<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use App\Services\Tenant\Orders\OrderStockReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('the last unit is reserved once and a second order cannot reserve it', function (): void {
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function (): void {
        $db = DB::connection('tenant');
        $now = now();
        $categoryId = $db->table('categories')->insertGetId(['uuid' => (string) Str::uuid(), 'record_type' => 1,
            'name' => 'Test', 'slug' => 'test', 'position' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $productId = $db->table('products')->insertGetId(['uuid' => (string) Str::uuid(), 'category_id' => $categoryId,
            'name' => 'Test', 'slug' => 'test', 'type' => 1, 'allows_customization' => false, 'sale_unit' => 'pièce',
            'status' => 2, 'published_at' => $now, 'is_featured' => false, 'indexable' => true, 'created_at' => $now, 'updated_at' => $now]);
        $variantId = $db->table('product_variants')->insertGetId(['uuid' => (string) Str::uuid(), 'product_id' => $productId,
            'label' => 'Standard', 'sku' => 'TEST', 'combination_signature' => hash('sha256', 'standard'), 'sale_price' => '100.00',
            'unit_cost' => '50.00', 'physical_stock' => 1, 'reserved_stock' => 0, 'quarantine_stock' => 0,
            'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variantId, 'variant_sequence' => 1,
            'type' => 1, 'physical_delta' => 1, 'reserved_delta' => 0, 'quarantine_delta' => 0,
            'return_received_delta' => 0, 'return_restocked_delta' => 0, 'return_lost_delta' => 0, 'return_missing_delta' => 0,
            'physical_before' => 0, 'physical_after' => 1, 'reserved_before' => 0, 'reserved_after' => 0,
            'quarantine_before' => 0, 'quarantine_after' => 0, 'unit_cost_snapshot' => '50.00', 'loss_amount' => '0.00',
            'operation_key' => 'opening', 'correlation_id' => (string) Str::uuid(), 'created_at' => $now]);
        $orders = [];
        foreach ([1, 2] as $number) {
            $orderId = $db->table('orders')->insertGetId(['uuid' => (string) Str::uuid(), 'number' => 'TEST-'.$number,
                'data_policy_version' => 'v1', 'data_notice_acknowledged_at' => $now, 'order_type' => 1, 'channel' => 1,
                'commercial_status' => 1, 'submission_key' => 'test-'.$number, 'submission_hash' => hash('sha256', 'test-'.$number),
                'lock_version' => 1, 'retention_hold' => false, 'created_at' => $now, 'updated_at' => $now]);
            $revisionId = $db->table('order_revisions')->insertGetId(['uuid' => (string) Str::uuid(), 'order_id' => $orderId,
                'province_uuid' => (string) Str::uuid(), 'municipality_uuid' => (string) Str::uuid(), 'revision_number' => 1,
                'currency' => 'DZD', 'country_code' => 'DZ', 'legal_seller_snapshot' => '{}', 'shipping_tax_snapshot' => '{}',
                'recipient_last_name' => 'Client', 'phone' => '+213555000000', 'address' => 'Test', 'province_name' => 'Alger',
                'municipality_name' => 'Alger', 'delivery_mode' => 1, 'catalog_subtotal' => '100.00', 'applied_subtotal' => '100.00',
                'customer_shipping_fee' => '0.00', 'shipping_discount' => '0.00', 'shipping_charge_bearer' => 1,
                'merchant_shipping_amount' => '0.00', 'order_total' => '100.00', 'amount_to_collect' => '100.00',
                'sales_terms_version' => 'v1', 'sales_terms_snapshot' => '{}', 'created_at' => $now]);
            $db->table('order_items')->insert(['uuid' => (string) Str::uuid(), 'revision_id' => $revisionId,
                'product_id' => $productId, 'variant_id' => $variantId, 'product_name' => 'Test', 'variant_name' => 'Standard',
                'sku' => 'TEST', 'quantity' => 1, 'catalog_unit_price' => '100.00', 'applied_unit_price' => '100.00',
                'is_price_overridden' => false, 'price_origin' => 1, 'unit_cost_snapshot' => '50.00', 'line_total' => '100.00',
                'tax_snapshot' => '{}', 'created_at' => $now]);
            $db->table('orders')->where('id', $orderId)->update(['current_revision_id' => $revisionId]);
            $orders[] = [$orderId, $revisionId];
        }
        $service = app(OrderStockReservation::class);
        $central = DB::connection('mysql')->getDatabaseName();
        $input = new InputStream();
        $worker = base_path('tests/Support/OrderReservationWorker.php');
        $first = new Process([PHP_BINARY, $worker, $central, (string) tenant()->getTenantKey(), (string) $orders[0][0], (string) $orders[0][1], '1']);
        $second = new Process([PHP_BINARY, $worker, $central, (string) tenant()->getTenantKey(), (string) $orders[1][0], (string) $orders[1][1], '0']);
        $first->setInput($input)->setTimeout(45)->start();
        try {
            $output = '';
            $deadline = microtime(true) + 20;
            while (! str_contains($output, "reserved\n") && $first->isRunning() && microtime(true) < $deadline) {
                $output .= $first->getIncrementalOutput();
                usleep(50000);
            }
            expect($output)->toContain("reserved\n");
            $second->setTimeout(45)->start();
            $started = '';
            $deadline = microtime(true) + 20;
            while (! str_contains($started, "started\n") && $second->isRunning() && microtime(true) < $deadline) {
                $started .= $second->getIncrementalOutput();
                usleep(50000);
            }
            expect($started)->toContain("started\n");
            usleep(300000);
            expect($second->isRunning())->toBeTrue();
            $input->write("commit\n");
            $input->close();
            $first->wait();
            $second->wait();
            expect($first->getExitCode())->toBe(0)
                ->and($second->getExitCode())->toBe(2)
                ->and($second->getOutput())->toContain('unavailable');
        } finally {
            if ($first->isRunning()) $first->stop(1);
            if ($second->isRunning()) $second->stop(1);
        }
        $db->transaction(fn () => $service->reserve(...$orders[0]));
        expect(fn () => $db->transaction(fn () => $service->reserve(...$orders[1])))->toThrow(ValidationException::class);
        expect((int) $db->table('product_variants')->where('id', $variantId)->value('reserved_stock'))->toBe(1)
            ->and($db->table('stock_movements')->where('variant_id', $variantId)->count())->toBe(2);
        $db->transaction(fn () => $service->release(...$orders[0]));
        $db->transaction(fn () => $service->release(...$orders[0]));
        $db->transaction(fn () => $service->reserve(...$orders[1]));
        expect((int) $db->table('product_variants')->where('id', $variantId)->value('reserved_stock'))->toBe(1)
            ->and($db->table('stock_movements')->where('variant_id', $variantId)->count())->toBe(4);
    });
});
