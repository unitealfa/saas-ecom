<?php

namespace App\Services\Tenant\Products;

use App\Enums\MediaVisibilityEnum;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProductImageService
{
    /** @param array<string, mixed> $data */
    public function add(User $actor, string $productUuid, array $data, UploadedFile $file): string
    {
        abort_unless(tenancy()->initialized, 403);
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['image' => 'Format non autorisé.']),
        };
        $size = getimagesize($file->getRealPath());
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] > 5000 || $size[1] > 5000) {
            throw ValidationException::withMessages(['image' => 'Dimensions de l’image invalides.']);
        }
        $written = null;
        $committed = false;
        try {
            DB::connection('tenant')->transaction(function () use ($actor, $productUuid, $data, $file, $mime, $extension, $size, &$written, &$committed): void {
                if ($written !== null) {
                    Storage::disk('local')->delete($written);
                    $written = null;
                }
                $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
                abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
                $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('images', Product::class);
                $product = Product::where('uuid', $productUuid)->lockForUpdate()->firstOrFail();
                $parent = empty($data['variant_uuid']) ? $product : $product->variants()->where('uuid', $data['variant_uuid'])->lockForUpdate()->firstOrFail();
                $gallery = Media::where('model_type', $parent->getMorphClass())->where('model_id', $parent->id)->where('collection_name', 'gallery');
                $primary = ! $gallery->exists() || (bool) ($data['is_primary'] ?? false);
                if ($primary) {
                    (clone $gallery)->where('is_primary', true)->update(['is_primary' => false]);
                }
                $path = $file->storeAs('shops/'.tenant()->uuid.'/products', (string) Str::uuid().'.'.$extension, 'local');
                if (! is_string($path)) {
                    throw ValidationException::withMessages(['image' => 'Enregistrement impossible.']);
                }
                $written = $path;
                $media = new Media;
                $media->forceFill(['created_by_id' => $actor->id, 'storage_key' => $path,
                    'model_id' => $parent->id, 'model_type' => $parent->getMorphClass(), 'collection_name' => 'gallery',
                    'disk' => 'local', 'mime_type' => $mime, 'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'size_bytes' => $file->getSize(), 'width' => $size[0], 'height' => $size[1], 'alt_text' => $data['alt_text'] ?? null,
                    'visibility' => MediaVisibilityEnum::PUBLIC->value, 'position' => ((int) (clone $gallery)->max('position')) + 1,
                    'is_primary' => $primary, 'file_hash' => hash_file('sha256', $file->getRealPath())])->save();
                activity()->causedBy($actor)->performedOn($parent)->event('product_image_added')->withProperties(['media_uuid' => $media->uuid])->log('Image ajoutée à la galerie.');
                DB::connection('tenant')->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });
            }, 3);
        } catch (Throwable $exception) {
            if (! $committed && $written !== null) {
                Storage::disk('local')->delete($written);
            }
            throw $exception;
        }

        return $written;
    }
}
