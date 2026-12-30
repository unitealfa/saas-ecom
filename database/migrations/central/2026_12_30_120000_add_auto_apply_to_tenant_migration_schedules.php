<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_migration_schedules', function (Blueprint $table): void {
            $table->boolean('auto_apply')->default(false)->after('enabled');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_migration_schedules', function (Blueprint $table): void {
            $table->dropColumn('auto_apply');
        });
    }
};
