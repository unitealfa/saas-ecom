<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // One atomic MySQL ALTER: only the unique index is replaced, no row is changed.
        DB::connection('tenant')->statement('ALTER TABLE content_pages DROP INDEX uq_content_pages_landing_product, ADD INDEX ix_content_pages_product_quota (page_kind, product_id, deleted_at, id)');
    }

    public function down(): void
    {
        // The old constraint even counted archived pages. Never delete history to rollback.
        if (DB::connection('tenant')->table('content_pages')->where('page_kind', 2)
            ->select('product_id')->groupBy('product_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new \RuntimeException('Retour à la contrainte historique impossible : plusieurs Landing Pages existent pour un produit.');
        }
        DB::connection('tenant')->statement('ALTER TABLE content_pages DROP INDEX ix_content_pages_product_quota, ADD UNIQUE INDEX uq_content_pages_landing_product (landing_product_id)');
    }
};
