<?php

use App\Models\Central\Tenants\Tenant;
use App\Services\Tenant\Orders\OrderStockReservation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $central, $tenantId, $orderId, $revisionId, $hold] = $argv;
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
echo "started\n";
flush();
try {
    DB::connection('tenant')->transaction(function () use ($orderId, $revisionId, $hold): void {
        app(OrderStockReservation::class)->reserve((int) $orderId, (int) $revisionId);
        echo "reserved\n";
        flush();
        if ($hold === '1') {
            fgets(STDIN);
        }
    }, 3);
    echo "committed\n";
} catch (ValidationException) {
    echo "unavailable\n";
    exit(2);
}
