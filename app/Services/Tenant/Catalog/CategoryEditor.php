<?php

namespace App\Services\Tenant\Catalog;

use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CategoryEditor
{
    public function state(Category $category): string
    {
        return hash('sha256', json_encode($category->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $uuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', Category::class);
            $category = Category::where('record_type', 1)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->state($category), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Cette catégorie a été modifiée. Rechargez la page.']);
            }
            $parent = null;
            if (! empty($data['parent_uuid'])) {
                $parent = Category::withTrashed()->where('record_type', 1)->where('uuid', $data['parent_uuid'])->lockForUpdate()->first();
                if ($parent === null || ($parent->trashed() && $parent->id !== $category->parent_id)) {
                    throw ValidationException::withMessages(['parent_uuid' => 'Cette catégorie parente est indisponible.']);
                }
                $ancestor = $parent;
                $seen = [];
                while ($ancestor !== null) {
                    if ($ancestor->id === $category->id || isset($seen[$ancestor->id])) {
                        throw ValidationException::withMessages(['parent_uuid' => 'Ce choix créerait une boucle dans les catégories.']);
                    }
                    $seen[$ancestor->id] = true;
                    $ancestor = $ancestor->parent_id === null ? null : Category::withTrashed()
                        ->where('record_type', 1)->whereKey($ancestor->parent_id)->lockForUpdate()->firstOrFail();
                }
            }
            if (Category::withTrashed()->where('record_type', 1)->where('slug', $data['slug'])->where('id', '!=', $category->id)->exists()) {
                throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé par une catégorie.']);
            }
            $category->forceFill(['name' => $data['name'], 'slug' => $data['slug'], 'description' => $data['description'] ?? null,
                'parent_id' => $parent?->id, 'position' => $data['position'],
                'is_active' => $data['is_active'] ?? $category->is_active])->save();
            activity()->causedBy($actor)->performedOn($category)->event('category_updated')
                ->withProperties(['uuid' => $category->uuid])->log('Catégorie modifiée.');
        }, 3);
    }
}
