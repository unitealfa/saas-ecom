<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_revisions', function (Blueprint $table): void {
            $table->uuid('carrier_uuid')->nullable();
            $table->json('carrier_snapshot')->nullable();
        });

        DB::unprepared("CREATE TRIGGER guard_order_revisions_carrier_choice BEFORE UPDATE ON order_revisions FOR EACH ROW
            BEGIN
                IF NOT (OLD.carrier_uuid <=> NEW.carrier_uuid) OR NOT (OLD.carrier_snapshot <=> NEW.carrier_snapshot) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order revision carrier snapshot is immutable';
                END IF;
            END");
    }

    public function down(): void
    {
        if (DB::table('order_revisions')->whereNotNull('carrier_uuid')->orWhereNotNull('carrier_snapshot')->exists()) {
            throw new RuntimeException('Les instantanés de transporteur des commandes doivent être conservés.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS guard_order_revisions_carrier_choice');
        Schema::table('order_revisions', function (Blueprint $table): void {
            $table->dropColumn(['carrier_uuid', 'carrier_snapshot']);
        });
    }
};
