<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('content_page_revisions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('content_page_id')->constrained('content_pages', indexName: 'fk_content_page_revisions_page')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['content_page_id', 'version'], 'uq_content_page_revisions_version');
        });

        DB::connection('tenant')->statement(<<<'SQL'
            INSERT INTO content_page_revisions (uuid, content_page_id, version, snapshot, created_at)
            SELECT UUID(), id, version,
                JSON_OBJECT('slug', slug, 'title', title, 'content', content, 'meta_title', meta_title,
                    'meta_description', meta_description, 'indexable', indexable, 'is_published', is_published,
                    'published_at', published_at, 'deleted_at', deleted_at), CURRENT_TIMESTAMP
            FROM content_pages
        SQL);

        DB::connection('tenant')->unprepared("CREATE TRIGGER guard_content_page_revisions_update BEFORE UPDATE ON content_page_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Content page revisions are immutable'");
        DB::connection('tenant')->unprepared("CREATE TRIGGER guard_content_page_revisions_delete BEFORE DELETE ON content_page_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Content page revisions are immutable'");
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared('DROP TRIGGER IF EXISTS guard_content_page_revisions_update');
        DB::connection('tenant')->unprepared('DROP TRIGGER IF EXISTS guard_content_page_revisions_delete');
        Schema::connection('tenant')->dropIfExists('content_page_revisions');
    }
};
