<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Models\Central\Features\Feature;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Storefront\ContentPageRevision;
use App\Models\Tenant\Storefront\ContentPageUrl;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantQuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class LandingPageManager
{
    public function __construct(private readonly TenantQuotaService $quotas, private readonly LandingPageMarkup $markup) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): ContentPage
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $data): ContentPage {
            $this->lockShopAndAuthorize($actor);
            $product = Product::where('uuid', $data['product_uuid'])->lockForUpdate()->firstOrFail();
            abort_if($product->trashed() || $product->status === PublicationStatusEnum::ARCHIVED || $product->quota_disabled_at !== null, 404);
            $this->assertProductPageQuota($product->id);
            $this->assertPageQuota();
            $slug = $this->normalizeSlug($data['slug']);
            $this->assertSlugAvailable($slug);
            $this->assertUrlQuota(1);

            $page = new ContentPage;
            $page->forceFill([
                'product_id' => $product->id, 'page_kind' => ContentPageKindEnum::SALES, 'slug' => $slug,
                'type' => null, 'title' => trim($data['title']), 'content' => [], 'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null, 'canonical_url' => null, 'indexable' => (bool) ($data['indexable'] ?? false),
                'is_published' => false, 'published_at' => null, 'version' => 1,
            ])->save();
            $page->forceFill(['content' => $this->markup->validate($data['content'], $page)])->save();
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_created')->log('Landing Page créée en brouillon.');

            return $page;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $uuid, array $data): ContentPage
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): ContentPage {
            $this->lockShopAndAuthorize($actor);
            $page = $this->page($uuid, true);
            $this->assertVersion($page, (int) $data['expected_version']);
            $slug = $this->normalizeSlug($data['slug']);
            if ($slug !== $page->slug) {
                $this->assertSlugAvailable($slug, $page->id);
            }
            $content = $this->markup->validate($data['content'], $page);
            $metadata = [
                'slug' => $slug,
                'title' => trim($data['title']),
                'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null,
                'indexable' => (bool) ($data['indexable'] ?? false),
                'content' => $content,
            ];
            if ($page->is_published) {
                $storedContent = $page->content;
                $storedContent['draft'] = $metadata;
                $page->forceFill(['content' => $storedContent, 'version' => $page->version + 1])->save();
            } else {
                $page->forceFill([
                    'slug' => $slug, 'title' => $metadata['title'], 'content' => $content,
                    'meta_title' => $metadata['meta_title'], 'meta_description' => $metadata['meta_description'],
                    'indexable' => $metadata['indexable'], 'version' => $page->version + 1,
                ])->save();
            }
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_updated')->log('Landing Page modifiée.');

            return $page;
        }, 3);
    }

    public function publish(User $actor, string $uuid, int $version, bool $publish): ContentPage
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $uuid, $version, $publish): ContentPage {
            $this->lockShopAndAuthorize($actor, 'shop.storefront.publish');
            $page = $this->page($uuid, true);
            $this->assertVersion($page, $version);
            if ($publish) {
                if (! $this->pageWithinQuota($page)) {
                    throw ValidationException::withMessages(['quota' => 'Cette page dépasse le quota actuel de votre offre.']);
                }
                $product = Product::whereKey($page->product_id)->lockForUpdate()->firstOrFail();
                abort_unless($product->status === PublicationStatusEnum::PUBLISHED && $product->quota_disabled_at === null
                    && $product->variants()->where('is_active', true)->exists(), 422, 'Le produit doit être publié et accessible avant la Landing Page.');
                $this->markup->segments($page, true);
                $draft = $page->content['draft'] ?? null;
                $newSlug = is_array($draft) ? $this->normalizeSlug($draft['slug'] ?? '') : $page->slug;
                $slugChanged = $newSlug !== $page->slug;
                $this->assertUrlQuota(1 + $page->additionalUrls()->count() + (int) $slugChanged);
                if ($slugChanged) {
                    $this->assertSlugAvailable($newSlug, $page->id);
                    $page->additionalUrls()->create(['slug' => $page->slug]);
                }
                if (is_array($draft)) {
                    $page->forceFill([
                        'slug' => $newSlug,
                        'title' => $draft['title'],
                        'content' => $draft['content'],
                        'meta_title' => $draft['meta_title'],
                        'meta_description' => $draft['meta_description'],
                        'indexable' => $draft['indexable'],
                    ]);
                }
            }
            $page->forceFill(['is_published' => $publish, 'published_at' => $publish ? now() : null, 'version' => $page->version + 1])->save();
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event($publish ? 'landing_page_published' : 'landing_page_unpublished')
                ->log($publish ? 'Landing Page publiée.' : 'Landing Page dépubliée.');

            return $page;
        }, 3);
    }

    public function archive(User $actor, string $uuid, int $version): void
    {
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $version): void {
            $this->lockShopAndAuthorize($actor);
            $page = $this->page($uuid, true);
            $this->assertVersion($page, $version);
            $page->forceFill(['is_published' => false, 'published_at' => null, 'version' => $page->version + 1])->save();
            $page->delete();
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_archived')->log('Landing Page archivée.');
        }, 3);
    }

    public function restore(User $actor, string $uuid, int $version): ContentPage
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $uuid, $version): ContentPage {
            $this->lockShopAndAuthorize($actor);
            $this->assertPageQuota();
            $page = ContentPage::withTrashed()->where('page_kind', ContentPageKindEnum::SALES->value)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            abort_unless($page->trashed(), 409);
            $this->assertVersion($page, $version);
            $product = Product::whereKey($page->product_id)->lockForUpdate()->firstOrFail();
            abort_if($product->status === PublicationStatusEnum::ARCHIVED || $product->quota_disabled_at !== null, 404);
            $this->assertProductPageQuota($product->id);
            $this->assertUrlQuota(1 + $page->additionalUrls()->count());
            $page->restore();
            $page->forceFill(['version' => $page->version + 1])->save();
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_restored')->log('Landing Page restaurée en brouillon.');

            return $page;
        }, 3);
    }

    public function addUrl(User $actor, string $uuid, int $version, string $value): ContentPageUrl
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $uuid, $version, $value): ContentPageUrl {
            $this->lockShopAndAuthorize($actor);
            $page = $this->page($uuid, true);
            $this->assertVersion($page, $version);
            $slug = $this->normalizeSlug($value);
            $this->assertSlugAvailable($slug);
            if (! $this->pageWithinQuota($page)) {
                throw ValidationException::withMessages(['quota' => 'Cette page dépasse le quota actuel de votre offre.']);
            }
            $this->assertUrlQuota(1 + $page->additionalUrls()->count() + 1);
            $url = $page->additionalUrls()->create(['slug' => $slug]);
            $page->increment('version');
            $this->recordRevision($page->refresh());
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_url_added')->withProperties(['url_uuid' => $url->uuid])->log('Adresse publique ajoutée.');

            return $url;
        }, 3);
    }

    public function removeUrl(User $actor, string $uuid, string $urlUuid, int $version): void
    {
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $urlUuid, $version): void {
            $this->lockShopAndAuthorize($actor);
            $page = $this->page($uuid, true);
            $this->assertVersion($page, $version);
            $page->additionalUrls()->where('uuid', $urlUuid)->firstOrFail()->delete();
            $page->increment('version');
            $this->recordRevision($page->refresh());
            activity()->causedBy($actor)->performedOn($page)->event('landing_page_url_removed')->log('Adresse publique retirée.');
        }, 3);
    }

    public function addImage(User $actor, string $uuid, UploadedFile $file): Media
    {
        return $this->addImages($actor, $uuid, [$file])[0];
    }

    /** @param list<UploadedFile> $files
     *  @return list<Media>
     */
    public function addImages(User $actor, string $uuid, array $files, ?int $expectedVersion = null): array
    {
        abort_unless(tenancy()->initialized, 403);
        $this->assertCanManageMedia($actor);
        if ($files === [] || count($files) > 10) {
            throw ValidationException::withMessages(['images' => 'Choisissez entre 1 et 10 images.']);
        }

        // Validate the entire batch before writing either database rows or files.
        $prepared = [];
        $total = 0;
        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw ValidationException::withMessages(['image' => 'Fichier image invalide.']);
            }
            $size = $file->getSize();
            if ($size === false || $size < 1 || $size > 10 * 1024 * 1024) {
                throw ValidationException::withMessages(['image' => 'Chaque image doit peser au maximum 10 Mio.']);
            }
            $total += $size;
            if ($total > 15 * 1024 * 1024) {
                throw ValidationException::withMessages(['images' => 'Le lot ne doit pas dépasser 15 Mio.']);
            }
            $extension = match ($file->getMimeType()) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                default => throw ValidationException::withMessages(['image' => 'Format d’image non autorisé.']),
            };
            $realPath = $file->getRealPath();
            if (! is_string($realPath)) {
                throw ValidationException::withMessages(['image' => 'Lecture de l’image impossible.']);
            }
            $dimensions = getimagesize($realPath);
            if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 5000 || $dimensions[1] > 5000 || $dimensions[0] * $dimensions[1] > 12000000) {
                throw ValidationException::withMessages(['image' => 'Dimensions d’image invalides (5 000 pixels maximum par côté).']);
            }
            $bytes = file_get_contents($realPath);
            $decoded = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
            if ($decoded === false) {
                throw ValidationException::withMessages(['image' => 'Image non décodable.']);
            }
            ob_start();
            try {
                imagealphablending($decoded, false);
                imagesavealpha($decoded, true);
                $ok = match ($extension) {
                    'jpg' => imagejpeg($decoded, null, 90),
                    'png' => imagepng($decoded),
                    'webp' => imagewebp($decoded, null, 90),
                };
                $clean = ob_get_contents();
            } finally {
                ob_end_clean();
                unset($decoded);
            }
            if (! $ok || ! is_string($clean) || strlen($clean) < 1 || strlen($clean) > 10 * 1024 * 1024) {
                throw ValidationException::withMessages(['image' => 'Image réencodée invalide ou trop volumineuse.']);
            }
            $prepared[] = [$file, $extension, $dimensions, strlen($clean), hash('sha256', $clean), $clean];
        }

        $paths = [];
        $committed = false;
        try {
            // No automatic transaction retry: file writes are not transactional.
            return DB::connection('tenant')->transaction(function () use ($actor, $uuid, $prepared, $expectedVersion, &$paths, &$committed): array {
                $this->lockShopAndAuthorize($actor, 'shop.storefront.media.update');
                $page = $this->page($uuid, true);
                if ($expectedVersion !== null) {
                    $this->assertVersion($page, $expectedVersion);
                }
                $position = (int) Media::where('model_type', $page->getMorphClass())->where('model_id', $page->id)
                    ->where('collection_name', 'landing-page')->max('position');
                $directory = 'shops/'.tenant()->uuid.'/landing-pages/'.$page->uuid;
                $result = [];
                foreach ($prepared as [$file, $extension, $dimensions, $size, $hash, $clean]) {
                    $filename = (string) Str::uuid().'.'.$extension;
                    $paths[] = $directory.'/'.$filename;
                     $path = $directory.'/'.$filename;
                    if (! Storage::disk('local')->put($path, $clean)) {
                        throw ValidationException::withMessages(['image' => 'Enregistrement impossible.']);
                    }
                    $media = new Media;
                    $media->forceFill([
                        'created_by_id' => $actor->id, 'storage_key' => $path, 'model_id' => $page->id, 'model_type' => $page->getMorphClass(),
                        'collection_name' => 'landing-page', 'disk' => 'local', 'mime_type' => $file->getMimeType(),
                        'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''), 'size_bytes' => $size,
                        'width' => $dimensions[0], 'height' => $dimensions[1], 'alt_text' => null, 'visibility' => MediaVisibilityEnum::PUBLIC->value,
                        'position' => ++$position, 'is_primary' => false, 'file_hash' => $hash,
                    ])->save();
                    $result[] = $media;
                }
                $page->increment('version');
                $this->recordRevision($page->refresh());
                DB::connection('tenant')->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                return $result;
            });
        } catch (Throwable $exception) {
            if (! $committed && $paths !== []) {
                Storage::disk('local')->delete($paths);
            }
            throw $exception;
        }
    }

    public function removeImage(User $actor, string $uuid, string $mediaUuid, int $version): void
    {
        $this->removeImages($actor, $uuid, [$mediaUuid], $version);
    }

    /** @param list<string> $mediaUuids */
    public function removeImages(User $actor, string $uuid, array $mediaUuids, int $version): void
    {
        if ($mediaUuids === [] || count($mediaUuids) > 50 || count(array_unique($mediaUuids)) !== count($mediaUuids)) {
            throw ValidationException::withMessages(['media' => 'Sélectionnez entre 1 et 50 images distinctes.']);
        }
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $mediaUuids, $version): void {
            $this->lockShopAndAuthorize($actor, 'shop.storefront.media.update');
            $page = $this->page($uuid, true);
            $this->assertVersion($page, $version);
            $images = Media::whereIn('uuid', $mediaUuids)->where('model_type', $page->getMorphClass())->where('model_id', $page->id)
                ->where('collection_name', 'landing-page')->lockForUpdate()->get();
            abort_unless($images->count() === count($mediaUuids), 404);
            $draftHtml = (string) ($page->content['draft']['content']['html'] ?? '');
            foreach ($images as $media) {
                if (str_contains((string) ($page->content['html'] ?? ''), (string) $media->uuid)
                    || str_contains($draftHtml, (string) $media->uuid)) {
                    throw ValidationException::withMessages(['image' => 'L’image « '.$media->original_name.' » est encore utilisée. Retirez-la du HTML, enregistrez et, si nécessaire, publiez les modifications avant de réessayer. Aucune image n’a été retirée.']);
                }
            }
            // Soft deletion only: old revision snapshots and their stored files are retained.
            foreach ($images as $media) {
                $media->delete();
            }
            $page->increment('version');
            $this->recordRevision($page->refresh());
        }, 3);
    }

    public function assertCanManage(User $actor): void
    {
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.content.update'), 403);
    }

    public function assertCanManageMedia(User $actor): void
    {
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
    }

    public function assertCanPreview(User $actor): void
    {
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.preview'), 403);
    }

    public function assertCanView(User $actor): void
    {
        abort_unless(tenancy()->initialized && (TenantAccess::allows($actor, 'shop.storefront.view')
            || TenantAccess::allows($actor, 'shop.storefront.content.update')
            || TenantAccess::allows($actor, 'shop.storefront.media.update')), 403);
    }

    /** @return array{pages: int, page_limit: int|null, urls_per_page: int|null, pages_per_product: int|null} */
    public function quotaSummary(): array
    {
        try {
            $pageLimit = app(TenantQuotaService::class)->limit('landing_pages');
        } catch (ValidationException) {
            $pageLimit = 0;
        }
        try {
            $urlLimit = app(TenantQuotaService::class)->limit('landing_page_urls_per_page');
        } catch (ValidationException) {
            $urlLimit = 0;
        }

        try {
            $productLimit = $this->quotas->limit(Feature::LANDING_PAGES_PER_PRODUCT_CODE);
        } catch (ValidationException) {
            $productLimit = 0;
        }

        return [
            'pages_per_product' => $productLimit,
            'pages' => ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->count(),
            'page_limit' => $pageLimit,
            'urls_per_page' => $urlLimit,
        ];
    }

    /** @param array{expected_version?: int|null, text: string} $data */
    public function saveSalesTerms(User $actor, array $data): ContentPage
    {
        $text = trim($data['text']);
        if ($text === '' || mb_strlen($text) > 50_000) {
            throw ValidationException::withMessages(['text' => 'Les conditions de vente sont obligatoires et limitées à 50 000 caractères.']);
        }

        return DB::connection('tenant')->transaction(function () use ($actor, $data, $text): ContentPage {
            $this->lockShopAndAuthorize($actor);
            $page = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT->value)->where('type', 'sales-terms')->lockForUpdate()->first();
            if ($page === null) {
                $slug = 'conditions-de-vente';
                $this->assertSlugAvailable($slug);
                $page = new ContentPage;
                $page->forceFill([
                    'product_id' => null, 'page_kind' => ContentPageKindEnum::CONTENT, 'slug' => $slug,
                    'type' => 'sales-terms', 'title' => 'Conditions de vente', 'content' => ['text' => '', 'draft_text' => $text],
                    'meta_title' => null, 'meta_description' => null, 'canonical_url' => null,
                    'indexable' => true, 'is_published' => false, 'published_at' => null, 'version' => 1,
                ])->save();
            } else {
                $this->assertVersion($page, (int) ($data['expected_version'] ?? 0));
                $content = $page->content;
                $content['draft_text'] = $text;
                $page->forceFill(['content' => $content, 'version' => $page->version + 1])->save();
            }
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event('sales_terms_saved')->withProperties(['version' => $page->version])->log('Conditions de vente enregistrées.');

            return $page;
        }, 3);
    }

    public function publishSalesTerms(User $actor, int $version, bool $publish): ContentPage
    {
        return DB::connection('tenant')->transaction(function () use ($actor, $version, $publish): ContentPage {
            $this->lockShopAndAuthorize($actor, 'shop.storefront.publish');
            $page = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT->value)->where('type', 'sales-terms')->lockForUpdate()->firstOrFail();
            $this->assertVersion($page, $version);
            $text = trim((string) ($page->content['draft_text'] ?? $page->content['text'] ?? ''));
            if ($publish && $text === '') {
                throw ValidationException::withMessages(['text' => 'Rédigez les conditions avant de les publier.']);
            }
            if ($publish && array_key_exists('draft_text', $page->content)) {
                $content = $page->content;
                $content['text'] = $text;
                unset($content['draft_text']);
                $page->content = $content;
            }
            $page->forceFill(['is_published' => $publish, 'published_at' => $publish ? now() : null, 'version' => $page->version + 1])->save();
            $this->recordRevision($page);
            activity()->causedBy($actor)->performedOn($page)->event($publish ? 'sales_terms_published' : 'sales_terms_unpublished')
                ->withProperties(['version' => $page->version])->log($publish ? 'Conditions de vente publiées.' : 'Conditions de vente dépubliées.');

            return $page;
        }, 3);
    }

    public function salesTerms(): ?ContentPage
    {
        return ContentPage::where('page_kind', ContentPageKindEnum::CONTENT->value)
            ->where('type', 'sales-terms')->where('is_published', true)
            ->whereNotNull('published_at')->where('published_at', '<=', now())->first();
    }

    private function lockShopAndAuthorize(User $actor, string $permission = 'shop.storefront.content.update'): Shop
    {
        abort_unless(tenancy()->initialized, 403);
        $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
        $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
        abort_unless(TenantAccess::allows($actor, $permission), 403);

        return $shop;
    }

    private function page(string $uuid, bool $lock): ContentPage
    {
        $query = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->where('uuid', $uuid);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    /** Oldest active pages occupy the available slots; downgrade never deletes content or URLs. */
    public function pageWithinQuota(ContentPage $page): bool
    {
        if ($page->trashed() || $page->page_kind !== ContentPageKindEnum::SALES) {
            return false;
        }
        try {
            $limit = $this->quotas->limit(Feature::LANDING_PAGES_CODE);
            $productLimit = $this->quotas->limit(Feature::LANDING_PAGES_PER_PRODUCT_CODE);
        } catch (ValidationException) {
            return false;
        }
        $occupancy = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->where('id', '<=', $page->id);

        return ($limit === null || (clone $occupancy)->count() <= $limit)
            && ($productLimit === null || $occupancy->where('product_id', $page->product_id)->count() <= $productLimit);
    }

    public function publicLinkAllowed(ContentPage $page, ?string $slug = null): bool
    {
        if (! $this->pageWithinQuota($page)) {
            return false;
        }
        try {
            $limit = $this->quotas->limit(Feature::LANDING_PAGE_URLS_CODE);
        } catch (ValidationException) {
            return false;
        }
        if ($limit !== null && $limit < 1) {
            return false;
        }
        if ($slug === null || $slug === $page->slug) {
            return true;
        }
        $alias = $page->additionalUrls()->where('slug', $slug)->first();
        return $alias !== null && ($limit === null || 1 + $page->additionalUrls()->where('id', '<=', $alias->id)->count() <= $limit);
    }

    /** Counts drafts and published pages; archives release slots but retain their URLs. */
    private function assertProductPageQuota(int $productId): void
    {
        $limit = $this->quotas->limit(Feature::LANDING_PAGES_PER_PRODUCT_CODE);
        if ($limit !== null && ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)
            ->where('product_id', $productId)->count() >= $limit) {
            throw ValidationException::withMessages(['product_uuid' => 'Le quota de Landing Pages pour ce produit est atteint.']);
        }
    }

    private function assertPageQuota(): void
    {
        $limit = $this->quotas->limit('landing_pages');
        if ($limit !== null && ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->count() >= $limit) {
            throw ValidationException::withMessages(['quota' => 'Le quota de Landing Pages de cette boutique est atteint.']);
        }
    }

    private function assertUrlQuota(int $count): void
    {
        $limit = $this->quotas->limit('landing_page_urls_per_page');
        if ($limit !== null && $count > $limit) {
            throw ValidationException::withMessages(['quota' => 'Le quota d’adresses publiques de cette Landing Page est atteint.']);
        }
    }

    private function assertSlugAvailable(string $slug, ?int $exceptPageId = null): void
    {
        $pages = ContentPage::withTrashed()->where('slug', $slug);
        if ($exceptPageId !== null) {
            $pages->where('id', '<>', $exceptPageId);
        }
        if ($pages->exists() || ContentPageUrl::where('slug', $slug)->exists()) {
            throw ValidationException::withMessages(['slug' => 'Cette adresse est déjà utilisée dans la boutique.']);
        }
    }

    private function normalizeSlug(string $slug): string
    {
        $slug = Str::slug($slug);
        if ($slug === '' || strlen($slug) > 255 || in_array($slug, ['admin', 'login', 'logout', 'pages', 'produits', 'categories', 'media'], true)) {
            throw ValidationException::withMessages(['slug' => 'Choisissez une adresse publique valide et disponible.']);
        }

        return $slug;
    }

    private function assertVersion(ContentPage $page, int $version): void
    {
        if ($page->version !== $version) {
            throw ValidationException::withMessages(['expected_version' => 'Cette Landing Page a changé. Rechargez la page.']);
        }
    }

    private function recordRevision(ContentPage $page): void
    {
        $snapshot = [
            'slug' => $page->slug, 'title' => $page->title, 'content' => $page->content,
            'meta_title' => $page->meta_title, 'meta_description' => $page->meta_description,
            'indexable' => $page->indexable, 'is_published' => $page->is_published,
            'published_at' => $page->published_at?->toIso8601String(), 'deleted_at' => $page->deleted_at?->toIso8601String(),
            'urls' => $page->additionalUrls()->orderBy('id')->pluck('slug')->all(),
            'media' => Media::where('model_type', $page->getMorphClass())->where('model_id', $page->id)
                ->where('collection_name', 'landing-page')->orderBy('position')->pluck('uuid')->all(),
        ];
        ContentPageRevision::forceCreate(['content_page_id' => $page->id, 'version' => $page->version, 'snapshot' => $snapshot, 'created_at' => now()]);
    }
}
