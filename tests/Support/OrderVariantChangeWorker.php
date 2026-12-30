<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Orders\OrderVariantChange;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $central, $tenantId, $actorId, $orderUuid, $revisionUuid, $itemUuid, $variantUuid, $hold] = $argv;
$mode = $argv[9] ?? 'variant';
$quantity = (int) ($argv[10] ?? 1);
if (! in_array($mode, ['variant', 'product', 'quantity'], true)) {
    throw new LogicException('Unsupported isolated order change mode.');
}
if (! app()->environment('testing') || ! preg_match('/^aydra_test_[a-f0-9]{12}_central_[a-f0-9]+$/D', $central)) {
    throw new LogicException('Worker accepts isolated test databases only.');
}
config(['database.connections.mysql.database' => $central, 'tenancy.database.central_connection' => 'mysql']);
DB::purge('mysql');
$tenant = Tenant::findOrFail((int) $tenantId);
if (! preg_match('/^aydra_test_[a-f0-9]{12}_boutique_[a-zA-Z0-9_-]+$/D', $tenant->database()->getName())) {
    throw new LogicException('Worker accepts isolated tenant databases only.');
}
tenancy()->initialize($tenant);
$actor = User::findOrFail((int) $actorId);
echo "started\n";
flush();
try {
    DB::connection('tenant')->transaction(function () use ($actor, $orderUuid, $revisionUuid, $itemUuid, $variantUuid, $hold, $mode, $quantity): void {
        $changes = app(OrderVariantChange::class);
        if ($mode === 'product') {
            $changes->replaceProduct($actor, $orderUuid, 1, $revisionUuid, $itemUuid, $variantUuid);
        } elseif ($mode === 'quantity') {
            $changes->changeQuantity($actor, $orderUuid, 1, $revisionUuid, $itemUuid, $quantity);
        } else {
            $changes->change($actor, $orderUuid, 1, $revisionUuid, $itemUuid, $variantUuid);
        }
        echo "changed\n";
        flush();
        if ($hold === '1') {
            fgets(STDIN);
        }
    }, 3);
    echo "committed\n";
} catch (ValidationException) {
    echo "stale\n";
    exit(2);
}
