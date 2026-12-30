<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->decimal('estimated_cost')->nullable()->change();
            $table->boolean('is_fragile')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::connection('tenant')->table('shipments')->whereNull('estimated_cost')->orWhereNull('is_fragile')->exists()) {
            throw new RuntimeException('Les valeurs inconnues des colis privés doivent être conservées.');
        }
        Schema::table('shipments', function (Blueprint $table): void {
            $table->decimal('estimated_cost')->nullable(false)->change();
            $table->boolean('is_fragile')->nullable(false)->change();
        });
    }
};
