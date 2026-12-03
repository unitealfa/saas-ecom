<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        throw new RuntimeException('Isolated tenant migration failure.');
    }

    public function down(): void {}
};
