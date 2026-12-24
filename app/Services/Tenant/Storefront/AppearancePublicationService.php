<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Storefront\AppearanceState;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\AppearanceMedia;
use App\Models\Tenant\Storefront\AppearancePage;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AppearancePublicationService
{
    private const array TEMPLATES = ['header_template', 'footer_template', 'home_template', 'category_template', 'cart_template'];

    public function __construct(private readonly AppearanceMediaService $media, private readonly TemplateRegistry $templates) {}

    /**
     * @param  list<string>|null  $imageUuids
     * @param  array<array-key, UploadedFile|array<array-key, UploadedFile>|null>  $uploads
     */
    public function publishPage(User $actor, int $expectedVersion, int $expectedPublishedVersion, ?string $categoryUuid, ?string $title, ?string $body, ?array $imageUuids, array $uploads = [], bool $includeContent = true): void
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        Validator::make(['category' => $categoryUuid, 'title' => $title, 'body' => $body, 'images' => $imageUuids], [
            'category' => ['nullable', 'uuid'], 'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:10000'], 'images' => ['nullable', 'array'], 'images.*' => ['required', 'uuid', 'distinct'],
        ])->validate();
        if ($categoryUuid !== null && ($includeContent || $title !== null || $body !== null)) {
            throw ValidationException::withMessages(['category' => 'Le contenu de la catégorie est géré dans le catalogue.']);
        }
        abort_if($imageUuids === null && $uploads !== [], 422);
        if (DB::connection('tenant')->transactionLevel() !== 0) {
            throw new \LogicException('La publication exige une transaction indépendante.');
        }
        $written = [];
        $committed = false;
        try {
            DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $expectedPublishedVersion, $categoryUuid, $title, $body, $imageUuids, $uploads, $includeContent, &$written, &$committed): void {
                $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
                abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
                $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
                abort_unless(TenantAccess::allows($actor, 'shop.storefront.publish'), 403);
                abort_unless($includeContent || $imageUuids !== null, 403);
                if ($includeContent) {
                    abort_unless(TenantAccess::allows($actor, 'shop.storefront.content.update'), 403);
                }
                if ($imageUuids !== null) {
                    abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
                }
                $states = Appearance::whereIn('state', [AppearanceState::DRAFT->value, AppearanceState::PUBLISHED->value])
                    ->orderBy('state')->lockForUpdate()->get()->keyBy(fn (Appearance $item): int => $item->state->value);
                $draft = $states->get(AppearanceState::DRAFT->value);
                $published = $states->get(AppearanceState::PUBLISHED->value);
                abort_unless($draft instanceof Appearance && $published instanceof Appearance, 409);
                if ($draft->version !== $expectedVersion || $published->version !== $expectedPublishedVersion) {
                    throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
                }
                $category = $categoryUuid === null ? null : Category::where('uuid', $categoryUuid)->where('record_type', 1)
                    ->where('is_active', true)->lockForUpdate()->firstOrFail();
                $draftPage = $draft->pages()->where('category_id', $category?->id)->lockForUpdate()->first();
                $publishedPage = $published->pages()->where('category_id', $category?->id)->lockForUpdate()->first();
                $links = $draftPage?->images()->with('media')->lockForUpdate()->get() ?? collect();
                $byUuid = $links->keyBy(fn (AppearanceMedia $link): string => $link->media->uuid);
                foreach ($imageUuids ?? [] as $uuid) {
                    $link = $byUuid->get($uuid);
                    abort_unless($link instanceof AppearanceMedia && $draftPage !== null, 422);
                    $media = Media::whereKey($link->media_id)->lockForUpdate()->firstOrFail();
                    $this->media->assertPublishable($shop, $draftPage, $media);
                }
                $newMedia = [];
                foreach ($uploads as $file) {
                    abort_unless($file instanceof UploadedFile && $file->isValid(), 422);
                    $path = $file->getRealPath();
                    $mime = $file->getMimeType();
                    $extension = match ($mime) {
                        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                        default => throw ValidationException::withMessages(['new_images' => 'Format d’image non autorisé.']),
                    };
                    $size = $file->getSize();
                    $dimensions = is_string($path) ? @getimagesize($path) : false;
                    if (! is_int($size) || $size < 1 || $size > 5 * 1024 * 1024 || $dimensions === false
                        || $dimensions['mime'] !== $mime || $dimensions[0] < 1 || $dimensions[0] > 5000
                        || $dimensions[1] < 1 || $dimensions[1] > 5000) {
                        throw ValidationException::withMessages(['new_images' => 'Image invalide ou trop volumineuse.']);
                    }
                    $stored = $file->storeAs('shops/'.tenant()->uuid.'/storefront', (string) Str::uuid().'.'.$extension, 'local');
                    if (! is_string($stored)) {
                        throw ValidationException::withMessages(['new_images' => 'Enregistrement de l’image impossible.']);
                    }
                    $written[] = $stored;
                    $sourceHash = hash_file('sha256', $path);
                    $storedPath = Storage::disk('local')->path($stored);
                    if (! is_file($storedPath)) {
                        throw ValidationException::withMessages(['new_images' => 'Image enregistrée introuvable.']);
                    }
                    $storedHash = hash_file('sha256', $storedPath);
                    if (! is_string($sourceHash) || ! is_string($storedHash) || ! hash_equals($sourceHash, $storedHash)) {
                        throw ValidationException::withMessages(['new_images' => 'Intégrité de l’image non vérifiée.']);
                    }
                    $media = new Media;
                    $media->forceFill(['created_by_id' => $actor->id, 'storage_key' => $stored, 'model_id' => $shop->id,
                        'model_type' => $shop->getMorphClass(), 'collection_name' => 'storefront-image', 'disk' => 'local',
                        'mime_type' => $mime, 'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                        'size_bytes' => $size, 'width' => $dimensions[0], 'height' => $dimensions[1],
                        'visibility' => MediaVisibilityEnum::PRIVATE->value, 'position' => 0, 'is_primary' => false,
                        'file_hash' => $sourceHash])->save();
                    $newMedia[] = $media;
                }
                foreach ([[$draft, $draftPage], [$published, $publishedPage]] as [$appearance, $page]) {
                    $page ??= (new AppearancePage)->forceFill(['appearance_id' => $appearance->id, 'category_id' => $category?->id,
                        'page_key' => $category === null ? 'home' : $category->uuid]);
                    if ($category === null && $includeContent) {
                        $page->forceFill(['title' => $title, 'body' => $body]);
                    }
                    $page->save();
                    if ($imageUuids !== null) {
                        AppearanceMedia::where('page_id', $page->id)->delete();
                        foreach ($imageUuids as $position => $uuid) {
                            (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $byUuid[$uuid]->media_id, 'position' => $position])->save();
                        }
                        foreach ($newMedia as $position => $media) {
                            (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $media->id,
                                'position' => count($imageUuids) + $position])->save();
                        }
                    }
                }
                $draft->forceFill(['version' => $draft->version + 1])->save();
                $published->forceFill(['version' => $published->version + 1])->save();
                activity()->causedBy($actor)->performedOn($published)->event('storefront_page_published')
                    ->withProperties(['category_uuid' => $categoryUuid, 'published_version' => $published->version])->log('Page de boutique publiée.');
                DB::connection('tenant')->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });
            }, 1);
        } catch (Throwable $exception) {
            if (! $committed && $written !== []) {
                try {
                    $referenced = Media::withTrashed()->useWritePdo()->whereIn('storage_key', $written)->pluck('storage_key')->all();
                    Storage::disk('local')->delete(array_values(array_diff($written, $referenced)));
                } catch (Throwable) {
                    // A database outage can make the commit outcome uncertain; retain the private files.
                }
            }
            throw $exception;
        }
    }

    public function applyTemplate(User $actor, int $expectedVersion, int $expectedPublishedVersion, string $field, ?string $template, ?string $categoryUuid = null, bool $replaceDraft = false): void
    {
        $families = ['header_template' => 'header', 'footer_template' => 'footer', 'home_template' => 'home', 'category_template' => 'category', 'cart_template' => 'cart', 'category_override' => 'category'];
        abort_unless(isset($families[$field]) && ($field === 'category_override' || $template !== null), 422);
        abort_if($replaceDraft && ! in_array($field, ['header_template', 'footer_template', 'cart_template'], true), 422);
        if ($field === 'cart_template') {
            abort_unless(\Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('storefront_appearances', 'cart_template'), 409);
        }
        if ($template !== null) {
            $this->templates->resolve($families[$field], $template);
        }
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $expectedPublishedVersion, $field, $template, $categoryUuid, $replaceDraft): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            $permission = match ($field) {
                'header_template' => 'shop.storefront.header.update',
                'footer_template' => 'shop.storefront.footer.update',
                default => 'shop.storefront.templates.update',
            };
            abort_unless(TenantAccess::allows($actor, $permission) && TenantAccess::allows($actor, 'shop.storefront.publish'), 403);
            $states = Appearance::whereIn('state', [AppearanceState::DRAFT->value, AppearanceState::PUBLISHED->value])
                ->orderBy('state')->lockForUpdate()->get()->keyBy(fn (Appearance $item): int => $item->state->value);
            $draft = $states->get(AppearanceState::DRAFT->value);
            $published = $states->get(AppearanceState::PUBLISHED->value);
            abort_unless($draft instanceof Appearance && $published instanceof Appearance, 409);
            if ($draft->version !== $expectedVersion || $published->version !== $expectedPublishedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $previousDraftTemplate = null;
            if ($field === 'category_override') {
                Validator::make(['category' => $categoryUuid], ['category' => ['required', 'uuid']])->validate();
                $category = Category::where('uuid', $categoryUuid)->where('record_type', 1)->where('is_active', true)->lockForUpdate()->firstOrFail();
                $draftPage = $draft->pages()->where('category_id', $category->id)->lockForUpdate()->first();
                $publishedPage = $published->pages()->where('category_id', $category->id)->lockForUpdate()->first();
                if ($draftPage?->template !== $publishedPage?->template) {
                    throw ValidationException::withMessages(['template' => 'Le brouillon de ce template diffère de la version publiée.']);
                }
                foreach ([[$draft, $draftPage], [$published, $publishedPage]] as [$appearance, $page]) {
                    if ($page === null && $template === null) {
                        continue;
                    }
                    $page ??= (new AppearancePage)->forceFill(['appearance_id' => $appearance->id, 'category_id' => $category->id, 'page_key' => $category->uuid]);
                    $page->forceFill(['template' => $template])->save();
                }
            } else {
                if ($draft->{$field} !== $published->{$field} && ! $replaceDraft) {
                    throw ValidationException::withMessages(['template' => 'Le brouillon de ce template diffère de la version publiée.']);
                }
                $previousDraftTemplate = $draft->{$field};
                $draft->forceFill([$field => $template]);
                $published->forceFill([$field => $template]);
            }
            $draft->forceFill(['version' => $draft->version + 1])->save();
            $published->forceFill(['version' => $published->version + 1])->save();
            activity()->causedBy($actor)->performedOn($published)->event('storefront_template_applied')
                ->withProperties(['field' => $field, 'category_uuid' => $categoryUuid, 'template' => $template, 'previous_draft_template' => $previousDraftTemplate, 'replace_draft_confirmed' => $replaceDraft])->log('Template appliqué.');
        }, 3);
    }

    public function publish(User $actor, int $expectedVersion): void
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.publish'), 403);
            $states = Appearance::whereIn('state', [AppearanceState::DRAFT->value, AppearanceState::PUBLISHED->value])
                ->orderBy('state')->lockForUpdate()->get()->keyBy(function (Appearance $item): int {
                    $state = $item->getAttribute('state');
                    if (! $state instanceof AppearanceState) {
                        throw new \LogicException('Invalid storefront appearance state cast.');
                    }

                    return $state->value;
                });
            $draft = $states->get(AppearanceState::DRAFT->value);
            $published = $states->get(AppearanceState::PUBLISHED->value);
            abort_unless($draft instanceof Appearance && $published instanceof Appearance, 409);
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            foreach (['header_template' => 'header', 'footer_template' => 'footer', 'home_template' => 'home', 'category_template' => 'category', 'cart_template' => 'cart'] as $field => $family) {
                if ($field === 'cart_template' && ! isset($draft->{$field})) {
                    continue;
                }
                $this->templates->resolve($family, $draft->{$field});
            }
            $pages = $draft->pages()->orderBy('id')->lockForUpdate()->get();
            $copies = [];
            foreach ($pages as $page) {
                if ($page->category_id !== null) {
                    $category = Category::withTrashed()->whereKey($page->category_id)->where('record_type', 1)
                        ->lockForUpdate()->firstOrFail();
                    if ($category->trashed()) {
                        continue;
                    }
                    abort_unless($page->page_key === $category->uuid, 422);
                }
                Validator::make($page->only(['title', 'body', 'template']), [
                    'title' => ['nullable', 'string', 'max:255'], 'body' => ['nullable', 'string', 'max:10000'],
                    'template' => ['nullable', 'string'],
                ])->validate();
                if ($page->template !== null) {
                    $this->templates->resolve('category', $page->template);
                }
                if ($page->category_id === null) {
                    abort_unless($page->page_key === 'home' && $page->template === null, 422);
                }
                $images = $page->images()->orderBy('id')->lockForUpdate()->get();
                foreach ($images as $image) {
                    $media = Media::whereKey($image->media_id)->lockForUpdate()->firstOrFail();
                    $this->media->assertPublishable($shop, $page, $media);
                }
                $copies[] = [$page, $images];
            }
            $old = $published->pages()->lockForUpdate()->get();
            AppearanceMedia::whereIn('page_id', $old->pluck('id'))->delete();
            $published->pages()->delete();
            foreach ($copies as [$source, $images]) {
                $page = new AppearancePage;
                $page->forceFill(['appearance_id' => $published->id, 'category_id' => $source->category_id,
                    'page_key' => $source->page_key, 'template' => $source->template,
                    'title' => $source->title, 'body' => $source->body])->save();
                foreach ($images as $image) {
                    (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $image->media_id,
                        'position' => $image->position])->save();
                }
            }
            $fields = array_values(array_filter(self::TEMPLATES, fn (string $field): bool => $field !== 'cart_template' || isset($draft->{$field})));
            $published->forceFill([...$draft->only($fields), 'version' => $published->version + 1])->save();
            $draft->forceFill(['version' => $draft->version + 1])->save();
            activity()->causedBy($actor)->performedOn($published)->event('storefront_appearance_published')
                ->withProperties(['draft_version' => $expectedVersion, 'published_version' => $published->version])
                ->log('Apparence de la boutique publiée.');
        }, 3);
    }
}
