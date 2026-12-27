<?php

use App\Models\Tenant\Permissions\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db): void {
            Permission::firstOrCreate(
                ['name' => 'shop.orders.view', 'guard_name' => Permission::GUARD],
                ['label' => 'Consulter les commandes de la boutique'],
            );
            $db->afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
        }, 3);
    }

    public function down(): void
    {
        throw new LogicException('La permission peut être attribuée. Son retrait automatique est interdit.');
    }
};
