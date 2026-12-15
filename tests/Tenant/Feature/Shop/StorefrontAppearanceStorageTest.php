<?php

use App\Enums\Tenant\Storefront\AppearanceState;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\Tenant\Users\StatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\AppearanceMedia;
use App\Models\Tenant\Storefront\AppearancePage;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use App\Services\Tenant\Storefront\AppearanceMediaService;
use App\Services\Tenant\Storefront\AppearancePublicationService;
use App\Services\Tenant\Storefront\AppearanceService;
use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('draft and published appearances retain independent page content', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        expect(Appearance::count())->toBe(0);
        $draft = new Appearance;
        $draft->forceFill(['state' => AppearanceState::DRAFT])->save();
        $published = new Appearance;
        $published->forceFill(['state' => AppearanceState::PUBLISHED])->save();
        $page = new AppearancePage;
        $page->forceFill(['appearance_id' => $draft->id, 'page_key' => 'home', 'title' => 'Brouillon'])->save();
        $live = new AppearancePage;
        $live->forceFill(['appearance_id' => $published->id, 'page_key' => 'home', 'title' => 'Publié'])->save();

        expect($draft->fresh()->version)->toBe(1)
            ->and($draft->fresh()->header_template)->toBe('classic')
            ->and($draft->pages()->sole()->title)->toBe('Brouillon')
            ->and($published->pages()->sole()->title)->toBe('Publié');
    });
});

test('page identity is unique per state and references an existing category', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = new Appearance;
        $appearance->forceFill(['state' => AppearanceState::DRAFT])->save();
        $page = new AppearancePage;
        $page->forceFill(['appearance_id' => $appearance->id, 'page_key' => 'home'])->save();

        expect(fn () => (new AppearancePage)->forceFill(['appearance_id' => $appearance->id, 'page_key' => 'home'])->save())
            ->toThrow(QueryException::class);
        expect(fn () => (new AppearancePage)->forceFill([
            'appearance_id' => $appearance->id, 'page_key' => 'category', 'category_id' => 999999999,
        ])->save())->toThrow(QueryException::class);
        expect(fn () => (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => 999999999])->save())
            ->toThrow(QueryException::class);
    });
});

test('a shop cannot contain two drafts or an unknown appearance state', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        (new Appearance)->forceFill(['state' => AppearanceState::DRAFT])->save();
        expect(fn () => (new Appearance)->forceFill(['state' => AppearanceState::DRAFT])->save())
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('storefront_appearances')->insert(['uuid' => Str::uuid(), 'state' => 3]))
            ->toThrow(QueryException::class);
    });
});

test('appearance data remains isolated between shops', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $first->run(fn () => (new Appearance)->forceFill(['state' => AppearanceState::DRAFT])->save());
    $second->run(fn () => expect(Appearance::count())->toBe(0));
});

test('default reading is side effect free and initialization is idempotent', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $service = app(AppearanceService::class);
        expect($service->published()['page'])->toBe('classic')->and(Appearance::count())->toBe(0);
        $service->initialize();
        $service->initialize();
        expect(Appearance::count())->toBe(2);
        $snapshot = $service->publishedSnapshot();
        expect($snapshot['configuration']['page'])->toBe('classic')->and($snapshot['images'])->toBe([]);
    });
});

test('draft version prevents stale writes and published settings remain unchanged', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $service = app(AppearanceService::class);
        $service->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo('shop.storefront.header.update');
        $service->updateDraftTemplates($actor, 1, ['header_template' => 'classic']);
        expect(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(2)
            ->and(Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()->version)->toBe(1);
        expect(fn () => $service->updateDraftTemplates($actor, 1, ['header_template' => 'classic']))->toThrow(ValidationException::class);
        expect(fn () => $service->updateDraftTemplates($actor, 2, ['header_template' => 'unknown']))->toThrow(ValidationException::class);
        expect(fn () => $service->updateDraftTemplates($actor, 2, ['header_template' => 123]))->toThrow(ValidationException::class);
        expect(fn () => $service->updateDraftTemplates($actor, 2, ['unknown' => 'classic']))->toThrow(ValidationException::class);
        expect(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(2);
        $actor->givePermissionTo('shop.storefront.content.update');
        $service->updateDraftContent($actor, 2, null, 'Titre', 'Texte');
        expect(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->pages()->sole()->title)->toBe('Titre')
            ->and($service->published()['title'])->toBeNull();
        expect(fn () => $service->updateDraftContent($actor, 2, null, 'Ancien', null))->toThrow(ValidationException::class);
        $actor->givePermissionTo('shop.storefront.media.update');
        $actor->givePermissionTo('shop.storefront.templates.update');
        $service->resetDraftPage($actor, 3, null);
        expect(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->pages()->sole()->title)->toBeNull()
            ->and($service->published()['title'])->toBeNull();
        expect(fn () => $service->resetDraftPage($actor, 3, null))->toThrow(ValidationException::class);
        $actor->givePermissionTo('shop.storefront.footer.update');
        $service->discardDraft($actor, 4);
        expect(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(5)
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->pages()->count())->toBe(0);
        expect(fn () => $service->discardDraft($actor, 4))->toThrow(ValidationException::class);
    });
});

test('applying a template requires publication permission and preserves unrelated draft content', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.header.update', 'shop.storefront.content.update']);
        $appearance->updateDraftContent($actor, 1, null, 'Brouillon privé', null);
        $publication = app(AppearancePublicationService::class);
        expect(fn () => $publication->applyTemplate($actor, 2, 1, 'header_template', 'minimal'))->toThrow(HttpException::class);
        $actor->givePermissionTo('shop.storefront.publish');
        $publication->applyTemplate($actor, 2, 1, 'header_template', 'minimal');
        expect($appearance->published()['header'])->toBe('minimal')
            ->and($appearance->published()['title'])->toBeNull()
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->pages()->sole()->title)->toBe('Brouillon privé');
        expect(fn () => $publication->applyTemplate($actor, 2, 1, 'header_template', 'classic'))->toThrow(ValidationException::class);
    });
});

test('a layout draft conflict requires explicit confirmation and does not publish other changes', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.header.update', 'shop.storefront.footer.update', 'shop.storefront.content.update', 'shop.storefront.publish']);
        $appearance->updateDraftTemplates($actor, 1, ['header_template' => 'minimal', 'footer_template' => 'minimal']);
        $appearance->updateDraftContent($actor, 2, null, 'Contenu privé', null);
        $service = app(AppearancePublicationService::class);
        expect(fn () => $service->applyTemplate($actor, 3, 1, 'header_template', 'contrast'))->toThrow(ValidationException::class);
        $service->applyTemplate($actor, 3, 1, 'header_template', 'contrast', replaceDraft: true);
        expect($appearance->published()['header'])->toBe('contrast')
            ->and($appearance->published()['footer'])->toBe('classic')
            ->and($appearance->published()['title'])->toBeNull();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->sole();
        expect($draft->footer_template)->toBe('minimal')->and($draft->pages()->sole()->title)->toBe('Contenu privé');
        expect(fn () => $service->applyTemplate($actor, 3, 1, 'footer_template', 'contrast', replaceDraft: true))->toThrow(ValidationException::class);
        $service->applyTemplate($actor, 4, 2, 'footer_template', 'contrast', replaceDraft: true);
        expect($appearance->published()['footer'])->toBe('contrast')->and($appearance->published()['header'])->toBe('contrast');
    });
});

test('each template family applies only its published field and category inheritance', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.header.update', 'shop.storefront.footer.update', 'shop.storefront.templates.update', 'shop.storefront.publish']);
        $category = new Category;
        $category->forceFill(['record_type' => 1, 'name' => 'Catégorie', 'slug' => 'categorie', 'position' => 0, 'is_active' => true])->save();
        $service = app(AppearancePublicationService::class);
        foreach (['header_template', 'footer_template', 'home_template', 'category_template'] as $index => $field) {
            $service->applyTemplate($actor, $index + 1, $index + 1, $field, 'minimal');
            expect(Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()->{$field})->toBe('minimal');
        }
        expect($appearance->published($category->id)['page'])->toBe('minimal');
        $service->applyTemplate($actor, 5, 5, 'category_override', 'contrast', $category->uuid);
        expect($appearance->published($category->id)['page'])->toBe('contrast');
        $service->applyTemplate($actor, 6, 6, 'category_override', null, $category->uuid);
        expect($appearance->published($category->id)['page'])->toBe('minimal')
            ->and($appearance->published()['header'])->toBe('minimal');
        $version = 7;
        foreach (['header_template' => 'header', 'footer_template' => 'footer'] as $field => $family) {
            foreach (['classic', 'contrast', 'editorial', 'minimal'] as $templateId) {
                $service->applyTemplate($actor, $version, $version, $field, $templateId);
                $version++;
                $configuration = $appearance->published();
                expect(Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()->{$field})->toBe($templateId)
                    ->and($configuration[$family])->toBe($templateId)
                    ->and($configuration['page'])->toBe('minimal');
                $template = app(TemplateRegistry::class)->forDisplay($family, $configuration[$family]);
                $data = ['profile' => ['shop_name' => 'Boutique test'], 'categories' => []];
                expect(view('storefront.templates.render', compact('template', 'data'))->render())
                    ->toContain('<'.$family.'>', 'Boutique test');
            }
        }
    });
});

test('publishing one page saves its submitted content and image without publishing another draft page', function (): void {
    Storage::fake('local');
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.content.update', 'shop.storefront.media.update']);
        $category = new Category;
        $category->forceFill(['record_type' => 1, 'name' => 'Catégorie privée', 'slug' => 'privee', 'position' => 0, 'is_active' => true])->save();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->sole();
        (new AppearancePage)->forceFill(['appearance_id' => $draft->id, 'category_id' => $category->id,
            'page_key' => $category->uuid, 'body' => 'Autre brouillon'])->save();
        $publication = app(AppearancePublicationService::class);
        expect(fn () => $publication->publishPage($actor, 1, 1, null, 'Titre', 'Texte', []))->toThrow(HttpException::class);
        $actor->givePermissionTo('shop.storefront.publish');
        $publication->publishPage($actor, 1, 1, null, 'Titre', 'Texte', [], [UploadedFile::fake()->image('photo.png')]);
        expect($appearance->published()['title'])->toBe('Titre')
            ->and($appearance->published()['body'])->toBe('Texte')
            ->and($appearance->published($category->id)['body'])->toBeNull()
            ->and($draft->fresh()->pages()->where('category_id', $category->id)->sole()->body)->toBe('Autre brouillon')
            ->and($appearance->publishedImages())->toHaveCount(1);
        expect(fn () => $publication->publishPage($actor, 1, 1, null, 'Périmé', null, []))->toThrow(ValidationException::class);
        expect(fn () => $publication->publishPage($actor, 2, 1, null, 'Périmé', null, []))->toThrow(ValidationException::class);
        expect($appearance->published()['title'])->toBe('Titre');
    });
});

test('category publication retains catalogue fields and rejects invalid cross-page media', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.media.update', 'shop.storefront.publish']);
        $category = new Category;
        $category->forceFill(['record_type' => 1, 'name' => 'Catalogue', 'slug' => 'catalogue', 'description' => 'Description', 'position' => 0, 'is_active' => true])->save();
        $publication = app(AppearancePublicationService::class);
        expect(fn () => $publication->publishPage($actor, 1, 1, $category->uuid, null, null, [(string) Str::uuid()], [], false))->toThrow(HttpException::class);
        expect($category->fresh()->name)->toBe('Catalogue')->and($category->fresh()->description)->toBe('Description')
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(1);
        $publication->publishPage($actor, 1, 1, $category->uuid, null, null, [], [], false);
        expect($category->fresh()->name)->toBe('Catalogue')->and($category->fresh()->description)->toBe('Description')
            ->and($appearance->published($category->id)['title'])->toBeNull();
    });
});

test('failed page publication retains previously published content and media', function (): void {
    Storage::fake('local');
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        app(AppearanceService::class)->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.content.update', 'shop.storefront.media.update', 'shop.storefront.publish']);
        $publication = app(AppearancePublicationService::class);
        $publication->publishPage($actor, 1, 1, null, 'Ancien titre', null, [], [UploadedFile::fake()->image('ancien.png')]);
        $before = Storage::disk('local')->allFiles('shops/'.tenant()->uuid.'/storefront');
        expect(fn () => $publication->publishPage($actor, 2, 2, null, 'Nouveau titre', null, [], [
            UploadedFile::fake()->image('nouveau.png'), UploadedFile::fake()->create('invalide.txt', 1, 'text/plain'),
        ]))->toThrow(ValidationException::class);
        expect(app(AppearanceService::class)->published()['title'])->toBe('Ancien titre')
            ->and(app(AppearanceService::class)->publishedImages())->toHaveCount(1)
            ->and(Storage::disk('local')->allFiles('shops/'.tenant()->uuid.'/storefront'))->toBe($before)
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(2);
    });
});

test('an actor from another shop cannot publish or alter its appearance', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $actor = $first->run(function (): User {
        app(AppearanceService::class)->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $user = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $user->givePermissionTo(['shop.storefront.content.update', 'shop.storefront.publish']);

        return $user;
    });
    $second->run(function () use ($actor): void {
        app(AppearanceService::class)->initialize();
        expect(fn () => app(AppearancePublicationService::class)->publishPage($actor, 1, 1, null, 'Interdit', null, null))
            ->toThrow(ModelNotFoundException::class);
        expect(app(AppearanceService::class)->published()['title'])->toBeNull()
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(1);
    });
});

test('a media editor can prepare a page without the text permission', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $service = app(AppearanceService::class);
        $service->initialize();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo('shop.storefront.media.update');
        $service->prepareMediaPage($actor, 1, null);
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->sole();
        expect($draft->version)->toBe(2)->and($draft->pages()->where('page_key', 'home')->exists())->toBeTrue();
        expect(fn () => $service->updateDraftContent($actor, 2, null, 'Interdit', null))->toThrow(HttpException::class);
        expect(fn () => $service->prepareMediaPage($actor, 1, null))->toThrow(ValidationException::class);
        $category = new Category;
        $category->forceFill(['record_type' => 1, 'name' => 'Catégorie', 'slug' => 'categorie', 'position' => 0, 'is_active' => true])->save();
        $service->prepareMediaPage($actor, 2, $category->uuid);
        $page = $draft->pages()->where('category_id', $category->id)->sole();
        $page->forceFill(['title' => 'Historique', 'body' => 'Conservé'])->save();
        $service->resetDraftPage($actor, 3, $category->uuid);
        expect($page->fresh()->title)->toBe('Historique')->and($page->fresh()->body)->toBe('Conservé')
            ->and($category->fresh()->name)->toBe('Catégorie');
    });
});

test('only the five appearance modification rights allow draft initialization', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo('shop.storefront.view');
        expect(TenantAccess::canInitializeStorefront($actor))->toBeFalse();
        foreach (['shop.storefront.templates.update', 'shop.storefront.header.update', 'shop.storefront.footer.update',
            'shop.storefront.content.update', 'shop.storefront.media.update'] as $permission) {
            $actor->givePermissionTo($permission);
            expect(TenantAccess::canInitializeStorefront($actor))->toBeTrue();
            $actor->revokePermissionTo($permission);
            $actor->unsetRelation('permissions');
        }
    });
});

test('draft images are versioned and cannot be read publicly before publication', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        Storage::fake('local');
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo('shop.storefront.media.update');
        app(AppearanceService::class)->initialize();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->sole();
        $page = new AppearancePage;
        $page->forceFill(['appearance_id' => $draft->id, 'page_key' => 'home'])->save();
        $media = app(AppearanceMediaService::class);
        $first = $media->add($actor, 1, $page->uuid, UploadedFile::fake()->image('one.png'));
        expect($media->draftImage($actor, $page->uuid, $first)->getStatusCode())->toBe(200);
        $unauthorized = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        expect(fn () => $media->draftImages($unauthorized, $page->uuid))->toThrow(HttpException::class);
        expect(fn () => $media->add($actor, 2, $page->uuid, UploadedFile::fake()->create('bad.svg', 1, 'image/svg+xml')))
            ->toThrow(ValidationException::class);
        $second = $media->add($actor, 2, $page->uuid, UploadedFile::fake()->image('two.png'));
        $media->reorder($actor, 3, $page->uuid, [$second, $first]);
        $draftImages = $media->draftImages($actor, $page->uuid);
        expect(array_is_list($draftImages))->toBeTrue()
            ->and(array_column($draftImages, 'uuid'))->toBe([$second, $first]);
        expect(fn () => $media->publishedImage($page->uuid, $first))->toThrow(ModelNotFoundException::class);
        expect(fn () => $media->remove($actor, 3, $page->uuid, $first))->toThrow(ValidationException::class);
        $replacement = $media->replace($actor, 4, $page->uuid, $first, UploadedFile::fake()->image('new.png'));
        $media->remove($actor, 5, $page->uuid, $replacement);
        expect(array_column($media->draftImages($actor, $page->uuid), 'uuid'))->toBe([$second]);
    });
});

test('appearance image references do not cross tenant databases', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    [$pageUuid, $mediaUuid] = $first->run(function (): array {
        Storage::fake('local');
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo('shop.storefront.media.update');
        app(AppearanceService::class)->initialize();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->sole();
        $page = new AppearancePage;
        $page->forceFill(['appearance_id' => $draft->id, 'page_key' => 'home'])->save();

        return [$page->uuid, app(AppearanceMediaService::class)->add($actor, 1, $page->uuid, UploadedFile::fake()->image('one.png'))];
    });
    $second->run(function () use ($pageUuid, $mediaUuid): void {
        expect(fn () => app(AppearanceMediaService::class)->publishedImage($pageUuid, $mediaUuid))
            ->toThrow(ModelNotFoundException::class);
    });
});

test('publication copies draft content and images atomically without exposing later draft changes', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        Storage::fake('local');
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        $actor->givePermissionTo(['shop.storefront.publish', 'shop.storefront.media.update', 'shop.storefront.content.update']);
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        $appearance->updateDraftContent($actor, 1, null, 'Titre', 'Texte');
        $page = Appearance::where('state', AppearanceState::DRAFT->value)->sole()->pages()->sole();
        $media = app(AppearanceMediaService::class);
        $first = $media->add($actor, 2, $page->uuid, UploadedFile::fake()->image('one.png'));
        $publish = app(AppearancePublicationService::class);
        $unauthorized = User::factory()->create(['status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now()]);
        expect(fn () => $publish->publish($unauthorized, 3))->toThrow(HttpException::class);
        $publish->publish($actor, 3);
        $livePage = Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()->pages()->sole();
        expect($appearance->published()['title'])->toBe('Titre')
            ->and($livePage->images()->count())->toBe(1)
            ->and(array_is_list($appearance->publishedImages()))->toBeTrue()
            ->and($appearance->publishedImages())->toHaveCount(1)
            ->and($media->publishedImage($livePage->uuid, $first)->getStatusCode())->toBe(200);
        expect(fn () => $publish->publish($actor, 3))->toThrow(ValidationException::class);
        $second = $media->replace($actor, 4, $page->uuid, $first, UploadedFile::fake()->image('two.png'));
        expect($media->publishedImage($livePage->uuid, $first)->getStatusCode())->toBe(200);
        expect(fn () => $media->publishedImage($livePage->uuid, $second))->toThrow(ModelNotFoundException::class);
        $path = Media::where('uuid', $second)->sole()->storage_key;
        $bytes = Storage::disk('local')->get($path);
        Storage::disk('local')->put($path, 'corrupted');
        expect(fn () => $publish->publish($actor, 5))->toThrow(HttpException::class);
        expect($media->publishedImage($livePage->uuid, $first)->getStatusCode())->toBe(200)
            ->and(Appearance::where('state', AppearanceState::DRAFT->value)->sole()->version)->toBe(5);
        Storage::disk('local')->put($path, $bytes);
        $publish->publish($actor, 5);
        $newPage = Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()->pages()->sole();
        expect($media->publishedImage($newPage->uuid, $second)->getStatusCode())->toBe(200);
        expect(fn () => $media->publishedImage($newPage->uuid, $first))->toThrow(ModelNotFoundException::class);
    });
});
