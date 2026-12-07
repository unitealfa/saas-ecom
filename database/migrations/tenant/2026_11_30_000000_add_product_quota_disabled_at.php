<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('products', function (Blueprint $table): void {
            $table->dateTime('quota_disabled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('products', function (Blueprint $table): void {
            $table->dropColumn('quota_disabled_at');
        });
    }
};
