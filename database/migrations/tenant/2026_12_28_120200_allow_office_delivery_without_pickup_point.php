<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE `order_revisions` DROP CHECK `ck_order_revisions_04129ae066`');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_04129ae066` CHECK (
            (`delivery_mode` IS NULL AND `address` IS NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 1 AND `address` IS NOT NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 2 AND `address` IS NULL AND (
                (`pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
                (`pickup_point_uuid` IS NOT NULL AND `pickup_point_snapshot` IS NOT NULL)
            ))
        )');
    }

    public function down(): void
    {
        if (DB::table('order_revisions')->where('delivery_mode', 2)->whereNull('pickup_point_uuid')->exists()) {
            throw new RuntimeException('Impossible de restaurer la contrainte : des commandes en bureau attendent encore le choix de la boutique.');
        }

        DB::statement('ALTER TABLE `order_revisions` DROP CHECK `ck_order_revisions_04129ae066`');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_04129ae066` CHECK (
            (`delivery_mode` IS NULL AND `address` IS NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 1 AND `address` IS NOT NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 2 AND `address` IS NULL AND `pickup_point_uuid` IS NOT NULL AND `pickup_point_snapshot` IS NOT NULL)
        )');
    }
};
