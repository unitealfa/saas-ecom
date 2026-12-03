<?php

use App\Models\Central\Tenants\Tenant;
use Illuminate\Support\Facades\Event;
use Stancl\Tenancy\Events\TenantCreated;
use Tests\TestCase;

test('tenant migrations implement every documented table field and local relationship', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::factory()->create();
    $database = $tenant->database();
    $created = false;
    try {
        $database->manager()->createDatabase($tenant);
        $created = true;
        tenancy()->initialize($tenant);
        $this->artisan('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--no-interaction' => true])->assertSuccessful();

        assertDocumentedDatabaseSchema('tenant');
        assertDocumentedAuthorizationConstraints('tenant');
        assertDocumentedTenantCatalogAndStockConstraints();
    } finally {
        try {
            tenancy()->end();
        } finally {
            if ($created) {
                TestCase::dropIsolatedMysqlDatabase($database->getName());
            }
        }
    }
});
