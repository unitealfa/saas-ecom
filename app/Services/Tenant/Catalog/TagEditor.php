<?php

namespace App\Services\Tenant\Catalog;

use App\Models\Tenant\Catalog\Tag;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class TagEditor
{
    public function state(Tag $tag): string
    {
        return hash('sha256', json_encode($tag->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $uuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', Tag::class);
            $tag = Tag::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->state($tag), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Cette étiquette a été modifiée. Rechargez la page.']);
            }
            if (Tag::withTrashed()->where('slug', $data['slug'])->where('id', '!=', $tag->id)->exists()) {
                throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé par une étiquette.']);
            }
            $tag->forceFill(['name' => $data['name'], 'slug' => $data['slug'],
                'description' => $data['description'] ?? null, 'is_active' => $data['is_active']])->save();
            activity()->causedBy($actor)->performedOn($tag)->event('tag_updated')
                ->withProperties(['uuid' => $tag->uuid])->log('Étiquette produit modifiée.');
        }, 3);
    }
}
