<?php

namespace App\Services\Tenant\Shop;

use App\DTOs\Tenant\Shop\ShopSettings;
use App\Enums\MediaVisibilityEnum;
use App\Jobs\Central\SyncTenantProfile;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Features\Feature;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User as CentralUser;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantQuotaService;
use App\Services\Tenant\Storefront\GuestCartLifetime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ShopProfileService
{
    private const array EDITABLE = [
        'description', 'about', 'business_type', 'contact_email', 'contact_phone',
        'contact_whatsapp', 'locale', 'timezone', 'theme_code', 'colors', 'cart_lifetime_days', 'checkout_requires_account',
    ];

    public function __construct(private ShopProfileCatalog $catalog, private TenantQuotaService $quotas) {}

    public function shop(): Shop
    {
        abort_unless(tenancy()->initialized, 403);
        $shop = Shop::query()->where('singleton', 1)->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);

        return $shop;
    }

    public function token(Shop $shop): string
    {
        return hash('sha256', json_encode($shop->only([...self::EDITABLE, 'logo_media_id', 'favicon_media_id']), JSON_THROW_ON_ERROR));
    }

    public function rename(User $actor, string $name, int $expectedVersion): void
    {
        abort_unless(tenancy()->initialized, 403);

        DB::connection('tenant')->transaction(function () use ($actor, $name, $expectedVersion): void {
            $shop = Shop::query()->where('singleton', 1)->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($actor->getKey())->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid && TenantAccess::isOwner($actor), 403);
            Gate::forUser($actor)->authorize('update', $shop);

            $version = DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($actor, $shop, $name, $expectedVersion): ?int {
                $owner = CentralUser::where('uuid', $actor->central_user_uuid)->lockForUpdate()->firstOrFail();
                $tenant = Tenant::where('uuid', $shop->tenant_uuid)->where('user_id', $owner->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($owner)->authorize('accessOwn', $tenant);
                if ($tenant->profile_version !== $expectedVersion || $shop->central_profile_version !== $expectedVersion) {
                    throw ValidationException::withMessages(['shop_name' => 'Le nom a changé. Rechargez la page après sa synchronisation.']);
                }
                if ($tenant->shop_name === $name) {
                    return null;
                }
                if (config('queue.connections.central-provisioning.driver') !== 'database'
                    || config('queue.connections.central-provisioning.connection') !== $tenant->getConnectionName()) {
                    throw new \LogicException('Profile projections require the central database queue.');
                }
                $before = $tenant->only(['shop_name', 'profile_version']);
                $tenant->shop_name = $name;
                $tenant->profile_version++;
                $tenant->save();
                SyncTenantProfile::dispatch($tenant->id, $tenant->uuid)->beforeCommit();
                Activity::create([
                    'log_name' => 'default', 'description' => 'Nom de la boutique modifié par son propriétaire.',
                    'subject_type' => $tenant->getMorphClass(), 'subject_id' => $tenant->getKey(),
                    'causer_type' => $owner->getMorphClass(), 'causer_id' => $owner->getKey(),
                    'event' => 'tenant_updated',
                    'properties' => ['before' => $before, 'after' => $tenant->only(array_keys($before))],
                ]);

                return $tenant->profile_version;
            }, 3);
            if ($version !== null) {
                $shop->forceFill(['shop_name' => $name, 'central_profile_version' => $version])->save();
                $this->catalog->invalidateAfterCommit($shop);
            }
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, array $data, ?UploadedFile $logo, ?UploadedFile $favicon, bool $brandingOnly = false): void
    {
        abort_unless(tenancy()->initialized, 403);

        $written = [];
        $committed = false;
        try {
            DB::connection('tenant')->transaction(function () use ($actor, $data, $logo, $favicon, $brandingOnly, &$written, &$committed): void {
                foreach ($written as $path) {
                    Storage::disk('local')->delete($path);
                }
                $written = [];
                $shop = Shop::query()->where('singleton', 1)->lockForUpdate()->firstOrFail();
                $actor = User::whereKey($actor->getKey())->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
                abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
                Gate::forUser($actor)->authorize('update', $shop);

                if (! hash_equals($this->token($shop), (string) $data['expected_state'])) {
                    throw ValidationException::withMessages(['expected_state' => 'Profil modifié entre-temps. Rechargez la page.']);
                }
                if ($brandingOnly) {
                    Gate::forUser($actor)->authorize('view', $shop);
                    Gate::forUser($actor)->authorize('branding', $shop);
                    if ($logo === null && $favicon === null) {
                        throw ValidationException::withMessages(['logo' => 'Choisissez au moins une image à remplacer.']);
                    }
                    // A branding submission must never overwrite profile fields.
                    $values = [];
                } else {
                    $settingKeys = ['business_type', 'theme_code', 'colors', 'cart_lifetime_days'];
                    $settings = ShopSettings::fromArray(array_replace(
                        $shop->only($settingKeys),
                        array_intersect_key($data, array_flip($settingKeys)),
                    ))->toArray();
                    if ($settings['cart_lifetime_days'] !== $shop->cart_lifetime_days) {
                        $limit = $this->quotas->limit(Feature::CART_LIFETIME_CODE);
                        if ($limit !== null && $settings['cart_lifetime_days'] > $limit) {
                            throw ValidationException::withMessages(['cart_lifetime_days' => "Votre offre autorise une durée maximale de {$limit} jour(s)."]);
                        }
                    }
                    $values = array_intersect_key($data, array_flip(self::EDITABLE));
                    // Legacy theme/color inputs remain supported; absent values are not written.
                    $values = array_replace($values, array_intersect_key($settings, $data));
                }

                if ($logo !== null) {
                    Gate::forUser($actor)->authorize('branding', $shop);
                    $values['logo_media_id'] = $this->storeBranding($shop, $actor, $logo, 'shop-logo', $written);
                }
                if ($favicon !== null) {
                    Gate::forUser($actor)->authorize('branding', $shop);
                    $values['favicon_media_id'] = $this->storeBranding($shop, $actor, $favicon, 'shop-favicon', $written);
                }
                if (isset($values['cart_lifetime_days'])) {
                    app(GuestCartLifetime::class)->deadline(now(), (int) $values['cart_lifetime_days']);
                }
                $shop->forceFill($values)->save();
                if ($shop->wasChanged('cart_lifetime_days')) {
                    app(GuestCartLifetime::class)->rebaseActiveCarts($shop->getConnection(), $shop->cart_lifetime_days);
                }
                activity()->causedBy($actor)->performedOn($shop)->event('shop_profile_updated')
                    ->withProperties(['changed_fields' => array_keys($values)])->log('Profil de la boutique modifié.');
                $shop->getConnection()->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });
                $this->catalog->invalidateAfterCommit($shop);
            }, 3);
        } catch (Throwable $exception) {
            if (! $committed && $written !== []) {
                try {
                    $referenced = Media::withTrashed()->useWritePdo()->whereIn('storage_key', $written)->pluck('storage_key')->all();
                    Storage::disk('local')->delete(array_values(array_diff($written, $referenced)));
                } catch (Throwable) {
                    // Preserve files when the database cannot confirm the transaction outcome.
                }
            }
            throw $exception;
        }
    }

    /** @param list<string> $written */
    private function storeBranding(Shop $shop, User $actor, UploadedFile $file, string $collection, array &$written): int
    {
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw ValidationException::withMessages([$collection => 'Format non autorisé.']),
        };
        $size = getimagesize($file->getRealPath());
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] > 5000 || $size[1] > 5000) {
            throw ValidationException::withMessages([$collection => 'Dimensions de l’image invalides.']);
        }
        $folder = 'shops/'.tenant()->uuid.'/branding';
        $path = $file->storeAs($folder, (string) Str::uuid().'.'.$extension, 'local');
        if (! is_string($path)) {
            throw ValidationException::withMessages([$collection => 'Enregistrement impossible.']);
        }
        $written[] = $path;

        // Preserve old records and files for history; retire their primary flag first.
        Media::query()->where('model_type', $shop->getMorphClass())->where('model_id', $shop->id)
            ->where('collection_name', $collection)->where('is_primary', true)->update(['is_primary' => false]);

        $media = new Media;
        $media->forceFill([
            'created_by_id' => $actor->id,
            'storage_key' => $path,
            'model_id' => $shop->id,
            'model_type' => $shop->getMorphClass(),
            'collection_name' => $collection,
            'disk' => 'local',
            'mime_type' => $mime,
            'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
            'size_bytes' => $file->getSize(),
            'width' => $size[0],
            'height' => $size[1],
            'visibility' => MediaVisibilityEnum::PUBLIC->value,
            'position' => 0,
            'is_primary' => true,
            'file_hash' => hash_file('sha256', $file->getRealPath()),
        ])->save();

        return $media->id;
    }

    public function branding(string $kind): StreamedResponse
    {
        abort_unless(in_array($kind, ['logo', 'favicon'], true), 404);
        $shop = $this->shop();
        $media = $kind === 'logo' ? $shop->logoMedia : $shop->faviconMedia;
        $collection = $kind === 'logo' ? 'shop-logo' : 'shop-favicon';
        abort_unless($media instanceof Media && ! $media->trashed()
            && $media->model_type === $shop->getMorphClass() && (int) $media->model_id === $shop->id
            && $media->collection_name === $collection && $media->disk === 'local'
            && $media->visibility === MediaVisibilityEnum::PUBLIC->value
            && in_array($media->mime_type, ['image/png', 'image/jpeg', 'image/webp'], true)
            && Storage::disk('local')->exists($media->storage_key), 404);

        return Storage::disk('local')->response($media->storage_key, $kind, [
            'Content-Type' => $media->mime_type,
            'Content-Security-Policy' => "default-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
