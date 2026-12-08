<?php

namespace App\Services\Tenant\Catalog;

use App\Models\Tenant\Catalog\Tag;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class TagCreator
{
    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('create', Tag::class);
            if (Tag::withTrashed()->where('record_type', 2)->where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé par une étiquette.']);
            }
            $tag = new Tag;
            $tag->forceFill(['record_type' => 2, 'parent_id' => null, 'name' => $data['name'],
                'slug' => $data['slug'], 'description' => $data['description'] ?? null,
                'position' => 0, 'is_active' => true])->save();
            activity()->causedBy($actor)->performedOn($tag)->event('tag_created')
                ->withProperties(['uuid' => $tag->uuid])->log('Étiquette produit créée.');
        }, 3);
    }
}
