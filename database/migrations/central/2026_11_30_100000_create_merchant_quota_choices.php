<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_quota_choices', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->foreignId('source_subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('target_plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignId('target_subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->string('stage', 16);
            $table->unsignedBigInteger('version');
            $table->json('selections');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_quota_choices');
    }
};
