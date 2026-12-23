<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::connection('tenant')->table('content_pages')->where('page_kind', 2)
            ->select('product_id')->groupBy('product_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new \RuntimeException('Plusieurs pages de vente actives existent déjà pour un produit. Corrigez-les avant la migration.');
        }

        Schema::connection('tenant')->table('content_pages', function (Blueprint $table): void {
            $table->unsignedBigInteger('landing_product_id')->nullable()
                ->storedAs('CASE WHEN page_kind = 2 THEN product_id ELSE NULL END');
            $table->unique('landing_product_id', 'uq_content_pages_landing_product');
        });

        Schema::connection('tenant')->create('content_page_urls', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('content_page_id')->constrained('content_pages', indexName: 'fk_content_page_urls_page')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->string('slug')->unique();
            $table->timestamps();
            $table->index(['content_page_id', 'id'], 'ix_content_page_urls_page');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('content_page_urls');
        Schema::connection('tenant')->table('content_pages', function (Blueprint $table): void {
            $table->dropUnique('uq_content_pages_landing_product');
            $table->dropColumn('landing_product_id');
        });
    }
};
