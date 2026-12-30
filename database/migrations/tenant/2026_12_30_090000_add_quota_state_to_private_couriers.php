<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_providers', function (Blueprint $table): void {
            $table->dateTime('quota_disabled_at')->nullable()->after('is_active');
            $table->index(['type', 'quota_disabled_at'], 'ix_shipping_providers_quota_type');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Le marqueur de quota des livreurs est conservé avec les données de livraison.');
    }
};
