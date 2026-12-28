<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_carriers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('carrier_uuid');
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique('carrier_uuid');
            $table->index('created_by_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('shop_carriers') && DB::table('shop_carriers')->exists()) {
            throw new RuntimeException('Les choix transporteur de la boutique doivent être conservés.');
        }

        Schema::dropIfExists('shop_carriers');
    }
};
