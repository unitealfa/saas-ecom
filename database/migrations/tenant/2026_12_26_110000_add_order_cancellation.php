<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->restrictOnDelete()->restrictOnUpdate();
            $table->text('cancellation_reason')->nullable();
        });
        $db = DB::connection('tenant');
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            $db->statement('ALTER TABLE orders ADD CONSTRAINT ck_order_cancellation_state CHECK ((cancelled_at IS NULL AND cancelled_by_id IS NULL AND cancellation_reason IS NULL) OR (cancelled_at IS NOT NULL AND cancelled_by_id IS NOT NULL AND commercial_status = 1 AND confirmed_revision_id IS NULL))');
            $db->unprepared("CREATE TRIGGER guard_order_cancellation_immutable BEFORE UPDATE ON orders FOR EACH ROW BEGIN IF OLD.cancelled_at IS NOT NULL AND (NOT (OLD.cancelled_at <=> NEW.cancelled_at) OR NOT (OLD.cancelled_by_id <=> NEW.cancelled_by_id) OR NOT (OLD.cancellation_reason <=> NEW.cancellation_reason)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order cancellation is immutable'; END IF; END");
        }
    }

    public function down(): void
    {
        throw new LogicException('La suppression des décisions d’annulation n’est pas autorisée.');
    }
};
