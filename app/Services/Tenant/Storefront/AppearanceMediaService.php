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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AppearanceMediaService
{
    private const string COLLECTION = 'storefront-image';

    public function add(User $actor, int $version, string $pageUuid, UploadedFile $file): string
    {
        return $this->write($actor, $version, $pageUuid, $file, null);
    }

    public function replace(User $actor, int $version, string $pageUuid, string $mediaUuid, UploadedFile $file): string
    {
        return $this->write($actor, $version, $pageUuid, $file, $mediaUuid);
    }

    public function remove(User $actor, int $version, string $pageUuid, string $mediaUuid): void
    {
        $this->mutate($actor, $version, $pageUuid, function (Shop $shop, AppearancePage $page) use ($mediaUuid): void {
            [$link] = $this->link($shop, $page, $mediaUuid);
            $link->delete();
        });
    }

    /** @param list<string> $mediaUuids */
    public function reorder(User $actor, int $version, string $pageUuid, array $mediaUuids): void
    {
        $this->mutate($actor, $version, $pageUuid, function (Shop $shop, AppearancePage $page) use ($mediaUuids): void {
            $links = $page->images()->with('media')->lockForUpdate()->get();
            $current = $links->map(function (AppearanceMedia $link) use ($shop): string {
                $this->assertMedia($shop, $link->media);

                return $link->media->uuid;
            })->all();
            if (count($mediaUuids) !== count(array_unique($mediaUuids)) || count($current) !== count($mediaUuids)
                || array_diff($current, $mediaUuids) !== [] || array_diff($mediaUuids, $current) !== []) {
                throw ValidationException::withMessages(['images' => 'La liste des images est invalide.']);
            }
            foreach ($mediaUuids as $position => $uuid) {
                $links->first(fn (AppearanceMedia $link): bool => $link->media->uuid === $uuid)
                    ->forceFill(['position' => $position])->save();
            }
        });
    }

    /** @return list<array{uuid: string, position: int, name: string, width: ?int, height: ?int}> */
    public function draftImages(User $actor, string $pageUuid): array
    {
        $shop = $this->shop();
        $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->firstOrFail();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.preview') || TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
        $page = AppearancePage::where('uuid', $pageUuid)->whereHas('appearance', fn ($q) => $q->where('state', AppearanceState::DRAFT->value))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhereHas('category', fn ($q) => $q->whereNull('deleted_at')))->firstOrFail();

        return array_values($page->images()->with('media')->get()->map(function (AppearanceMedia $link) use ($shop): array {
            $this->assertMedia($shop, $link->media);

            return ['uuid' => $link->media->uuid, 'position' => (int) $link->position,
                'name' => $link->media->original_name, 'width' => $link->media->width, 'height' => $link->media->height];
        })->all());
    }

    public function publishedImage(string $pageUuid, string $mediaUuid): StreamedResponse
    {
        $shop = $this->shop();
        $page = AppearancePage::where('uuid', $pageUuid)->whereHas('appearance', fn ($q) => $q->where('state', AppearanceState::PUBLISHED->value))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhereHas('category', fn ($q) => $q->where('record_type', 1)->where('is_active', true)->whereNull('deleted_at')))->firstOrFail();
        [, $media] = $this->link($shop, $page, $mediaUuid);

        return $this->response($media);
    }

    public function draftImage(User $actor, string $pageUuid, string $mediaUuid): StreamedResponse
    {
        $shop = $this->shop();
        $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->firstOrFail();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.preview') || TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
        $page = AppearancePage::where('uuid', $pageUuid)->whereHas('appearance', fn ($q) => $q->where('state', AppearanceState::DRAFT->value))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhereHas('category', fn ($q) => $q->whereNull('deleted_at')))->firstOrFail();
        [, $media] = $this->link($shop, $page, $mediaUuid);

        return $this->response($media);
    }

    /** @return list<string> Candidates only; deletion requires a fresh locked reference check. */
    public function unusedMedia(User $actor): array
    {
        $shop = $this->shop();
        $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->firstOrFail();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);

        $uuids = Media::where('model_type', $shop->getMorphClass())->where('model_id', $shop->id)
            ->where('collection_name', self::COLLECTION)->where('disk', 'local')
            ->whereNotIn('id', AppearanceMedia::select('media_id'))->pluck('uuid');
        $result = [];
        foreach ($uuids as $uuid) {
            if (! is_string($uuid)) {
                throw new \LogicException('Unexpected media UUID.');
            }
            $result[] = $uuid;
        }

        return $result;
    }

    private function response(Media $media): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->storage_key), 404);
        $path = $disk->path($media->storage_key);
        $actualHash = hash_file('sha256', $path);
        abort_unless(is_string($actualHash) && is_string($media->file_hash)
            && hash_equals($media->file_hash, $actualHash)
            && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === $media->mime_type, 404);

        return $disk->response($media->storage_key, null, [
            'Content-Type' => $media->mime_type, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'no-store',
        ]);
    }

    public function assertPublishable(Shop $shop, AppearancePage $page, Media $media): void
    {
        $this->assertMedia($shop, $media);
        abort_unless($page->images()->where('media_id', $media->id)->exists(), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->storage_key), 404);
        $path = $disk->path($media->storage_key);
        $size = filesize($path);
        $dimensions = @getimagesize($path);
        $hash = hash_file('sha256', $path);
        abort_unless(is_int($size) && $size > 0 && $size <= 5 * 1024 * 1024
            && $size === (int) $media->size_bytes && $dimensions !== false
            && $dimensions['mime'] === $media->mime_type
            && $dimensions[0] > 0 && $dimensions[0] <= 5000 && $dimensions[1] > 0 && $dimensions[1] <= 5000
            && $dimensions[0] === (int) $media->width && $dimensions[1] === (int) $media->height
            && is_string($hash) && is_string($media->file_hash) && hash_equals($media->file_hash, $hash), 404);
    }

    private function write(User $actor, int $version, string $pageUuid, UploadedFile $file, ?string $replaceUuid): string
    {
        $path = $file->getRealPath();
        if (! $file->isValid() || ! is_string($path)) {
            throw ValidationException::withMessages(['image' => 'Image invalide.']);
        }
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['image' => 'Format non autorisé.']),
        };
        $size = $file->getSize();
        $dimensions = @getimagesize($path);
        if (! is_int($size) || $size < 1 || $size > 5 * 1024 * 1024
            || $dimensions === false || $dimensions['mime'] !== $mime
            || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 5000 || $dimensions[1] > 5000) {
            throw ValidationException::withMessages(['image' => 'Image invalide ou trop volumineuse.']);
        }
        if (DB::connection('tenant')->transactionLevel() !== 0) {
            throw new \LogicException('Image upload requires an outermost transaction.');
        }
        $written = null;
        $committed = false;
        try {
            $uuid = $this->mutate($actor, $version, $pageUuid, function (Shop $shop, AppearancePage $page) use ($actor, $file, $mime, $extension, $size, $dimensions, $replaceUuid, &$written, &$committed): string {
                $old = $replaceUuid === null ? null : $this->link($shop, $page, $replaceUuid)[0];
                $position = $old->position ?? ((int) $page->images()->max('position') + 1);
                $written = $file->storeAs('shops/'.tenant()->uuid.'/storefront', (string) Str::uuid().'.'.$extension, 'local');
                if (! is_string($written)) {
                    throw ValidationException::withMessages(['image' => 'Enregistrement impossible.']);
                }
                $media = new Media;
                $media->forceFill(['created_by_id' => $actor->id, 'storage_key' => $written, 'model_id' => $shop->id,
                    'model_type' => $shop->getMorphClass(), 'collection_name' => self::COLLECTION, 'disk' => 'local',
                    'mime_type' => $mime, 'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'size_bytes' => $size, 'width' => $dimensions[0], 'height' => $dimensions[1],
                    'visibility' => MediaVisibilityEnum::PRIVATE->value, 'position' => 0, 'is_primary' => false,
                    'file_hash' => hash_file('sha256', $file->getRealPath())])->save();
                $old?->delete();
                (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $media->id, 'position' => $position])->save();
                DB::connection('tenant')->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                return $media->uuid;
            });

            return $uuid;
        } catch (Throwable $exception) {
            if (! $committed && is_string($written)) {
                try {
                    if (! Media::withTrashed()->useWritePdo()->where('storage_key', $written)->exists()) {
                        Storage::disk('local')->delete($written);
                    }
                } catch (Throwable) {
                    // Preserve the file if the transaction outcome cannot be confirmed.
                }
            }
            throw $exception;
        }
    }

    private function mutate(User $actor, int $version, string $pageUuid, callable $operation): mixed
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);

        return DB::connection('tenant')->transaction(function () use ($actor, $version, $pageUuid, $operation): mixed {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $page = $draft->pages()->where('uuid', $pageUuid)->lockForUpdate()->firstOrFail();
            if ($page->category_id !== null) {
                Category::whereKey($page->category_id)->where('record_type', 1)->lockForUpdate()->firstOrFail();
            }
            $result = $operation($shop, $page);
            $draft->forceFill(['version' => $draft->version + 1])->save();

            return $result;
        }, 1);
    }

    /** @return array{AppearanceMedia, Media} */
    private function link(Shop $shop, AppearancePage $page, string $uuid): array
    {
        $link = $page->images()->whereHas('media', fn ($q) => $q->where('uuid', $uuid)->whereNull('deleted_at'))->with('media')->firstOrFail();
        $this->assertMedia($shop, $link->media);

        return [$link, $link->media];
    }

    private function assertMedia(Shop $shop, ?Media $media): void
    {
        abort_unless($media !== null && ! $media->trashed() && $media->model_type === $shop->getMorphClass()
            && (int) $media->model_id === (int) $shop->id && $media->collection_name === self::COLLECTION
            && $media->disk === 'local' && $media->visibility === MediaVisibilityEnum::PRIVATE->value
            && in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true)
            && preg_match('~^shops/'.preg_quote((string) tenant()->uuid, '~').'/storefront/[a-f0-9-]{36}\.(?:jpg|png|webp)$~D', $media->storage_key) === 1, 404);
    }

    private function shop(): Shop
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        $shop = Shop::where('singleton', 1)->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);

        return $shop;
    }
}
