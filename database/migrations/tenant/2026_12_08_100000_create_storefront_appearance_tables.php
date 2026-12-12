<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_appearances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedTinyInteger('state')->unique();
            $table->unsignedBigInteger('version')->default(1);
            $table->string('header_template')->default('classic');
            $table->string('footer_template')->default('classic');
            $table->string('home_template')->default('classic');
            $table->string('category_template')->default('classic');
            $table->timestamps();
        });
        DB::statement('ALTER TABLE storefront_appearances ADD CONSTRAINT ck_storefront_appearance_state CHECK (state IN (1, 2))');

        Schema::create('storefront_appearance_pages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->foreignId('appearance_id')->constrained('storefront_appearances')->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->unsignedTinyInteger('category_record_type')->nullable()->storedAs('CASE WHEN category_id IS NOT NULL THEN 1 ELSE NULL END');
            $table->string('page_key');
            $table->string('template')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
            $table->unique(['appearance_id', 'page_key']);
            $table->unique(['appearance_id', 'category_id']);
            $table->foreign(['category_id', 'category_record_type'], 'fk_appearance_page_category_type')
                ->references(['id', 'record_type'])->on('categories')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE storefront_appearance_pages ADD CONSTRAINT ck_storefront_page_kind CHECK ((category_id IS NULL AND page_key = 'home' AND template IS NULL) OR (category_id IS NOT NULL AND page_key <> 'home'))");

        Schema::create('storefront_appearance_media', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('page_id')->constrained('storefront_appearance_pages')->restrictOnDelete();
            $table->foreignId('media_id')->constrained('media')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['page_id', 'media_id']);
        });

        DB::unprepared("CREATE TRIGGER guard_storefront_media_archive BEFORE UPDATE ON media FOR EACH ROW BEGIN IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL AND EXISTS (SELECT 1 FROM storefront_appearance_media WHERE media_id = OLD.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Media referenced by storefront appearance'; END IF; END");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS guard_storefront_media_archive');
        Schema::dropIfExists('storefront_appearance_media');
        Schema::dropIfExists('storefront_appearance_pages');
        Schema::dropIfExists('storefront_appearances');
    }
};
