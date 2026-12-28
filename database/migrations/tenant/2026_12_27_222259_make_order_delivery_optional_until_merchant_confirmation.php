<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE `order_revisions`
            MODIFY `address` TEXT NULL,
            MODIFY `delivery_mode` TINYINT UNSIGNED NULL,
            MODIFY `customer_shipping_fee` DECIMAL(8,2) NULL,
            MODIFY `shipping_discount` DECIMAL(8,2) NULL,
            MODIFY `shipping_charge_bearer` TINYINT UNSIGNED NULL,
            MODIFY `merchant_shipping_amount` DECIMAL(8,2) NULL,
            MODIFY `order_total` DECIMAL(8,2) NULL,
            MODIFY `amount_to_collect` DECIMAL(8,2) NULL');

        DB::statement('ALTER TABLE `order_revisions` DROP CHECK `ck_order_revisions_d4bb3f99ff`, DROP CHECK `ck_order_revisions_e85e1d3359`, DROP CHECK `ck_order_revisions_a6e668f934`, DROP CHECK `ck_order_revisions_04129ae066`');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_d4bb3f99ff` CHECK (`delivery_mode` IS NULL OR `delivery_mode` IN (1, 2))');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_e85e1d3359` CHECK (`shipping_charge_bearer` IS NULL OR `shipping_charge_bearer` IN (1, 2, 3))');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_a6e668f934` CHECK (
            `catalog_subtotal` >= 0 AND `applied_subtotal` >= 0 AND `return_cost_recovery_amount` >= 0 AND
            ((`customer_shipping_fee` IS NULL AND `shipping_discount` IS NULL AND `shipping_charge_bearer` IS NULL AND
              `merchant_shipping_amount` IS NULL AND `order_total` IS NULL AND `amount_to_collect` IS NULL) OR
             (`customer_shipping_fee` IS NOT NULL AND `shipping_discount` IS NOT NULL AND `shipping_charge_bearer` IS NOT NULL AND
              `merchant_shipping_amount` IS NOT NULL AND `order_total` IS NOT NULL AND `amount_to_collect` IS NOT NULL AND
              `customer_shipping_fee` >= 0 AND `shipping_discount` >= 0 AND `shipping_discount` <= `customer_shipping_fee` AND
              `merchant_shipping_amount` >= 0 AND `order_total` >= 0 AND `amount_to_collect` = `order_total` AND
              `order_total` = `applied_subtotal` + `customer_shipping_fee` - `shipping_discount` + `return_cost_recovery_amount`))
        )');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_04129ae066` CHECK (
            (`delivery_mode` IS NULL AND `address` IS NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 1 AND `address` IS NOT NULL AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR
            (`delivery_mode` = 2 AND `address` IS NULL AND `pickup_point_uuid` IS NOT NULL AND `pickup_point_snapshot` IS NOT NULL)
        )');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('order_revisions')->whereNull('delivery_mode')->orWhereNull('address')
            ->orWhereNull('customer_shipping_fee')->orWhereNull('shipping_discount')->orWhereNull('shipping_charge_bearer')
            ->orWhereNull('merchant_shipping_amount')->orWhereNull('order_total')->orWhereNull('amount_to_collect')->exists()) {
            throw new RuntimeException('Impossible de revenir au schéma précédent : des révisions attendent encore une confirmation de livraison.');
        }

        DB::statement('ALTER TABLE `order_revisions` DROP CHECK `ck_order_revisions_d4bb3f99ff`, DROP CHECK `ck_order_revisions_e85e1d3359`, DROP CHECK `ck_order_revisions_a6e668f934`, DROP CHECK `ck_order_revisions_04129ae066`');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_d4bb3f99ff` CHECK (`delivery_mode` IN (1, 2))');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_e85e1d3359` CHECK (`shipping_charge_bearer` IN (1, 2, 3))');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_a6e668f934` CHECK (`catalog_subtotal` >= 0 AND `applied_subtotal` >= 0 AND `customer_shipping_fee` >= 0 AND `shipping_discount` >= 0 AND `shipping_discount` <= `customer_shipping_fee` AND `merchant_shipping_amount` >= 0 AND `return_cost_recovery_amount` >= 0 AND `order_total` >= 0 AND `amount_to_collect` = `order_total` AND `order_total` = `applied_subtotal` + `customer_shipping_fee` - `shipping_discount` + `return_cost_recovery_amount`)');
        DB::statement('ALTER TABLE `order_revisions` ADD CONSTRAINT `ck_order_revisions_04129ae066` CHECK ((`delivery_mode` = 1 AND `pickup_point_uuid` IS NULL AND `pickup_point_snapshot` IS NULL) OR (`delivery_mode` = 2 AND `pickup_point_uuid` IS NOT NULL AND `pickup_point_snapshot` IS NOT NULL))');
        DB::statement('ALTER TABLE `order_revisions`
            MODIFY `address` TEXT NOT NULL,
            MODIFY `delivery_mode` TINYINT UNSIGNED NOT NULL,
            MODIFY `customer_shipping_fee` DECIMAL(8,2) NOT NULL,
            MODIFY `shipping_discount` DECIMAL(8,2) NOT NULL,
            MODIFY `shipping_charge_bearer` TINYINT UNSIGNED NOT NULL,
            MODIFY `merchant_shipping_amount` DECIMAL(8,2) NOT NULL,
            MODIFY `order_total` DECIMAL(8,2) NOT NULL,
            MODIFY `amount_to_collect` DECIMAL(8,2) NOT NULL');
    }
};
