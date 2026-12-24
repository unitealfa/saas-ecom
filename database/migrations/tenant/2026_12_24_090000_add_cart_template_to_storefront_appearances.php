<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storefront_appearances', function (Blueprint $table): void {
            $table->string('cart_template', 32)->default('classic');
        });
    }

    public function down(): void
    {
        if (DB::table('storefront_appearances')->where('cart_template', '<>', 'classic')->exists()) {
            throw new LogicException('Restaurez le modèle classique avant de retirer la colonne du panier.');
        }

        Schema::table('storefront_appearances', function (Blueprint $table): void {
            $table->dropColumn('cart_template');
        });
    }
};
