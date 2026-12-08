<?php

namespace App\Services\Tenant\Catalog;

use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CategoryCreator
{
    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('create', Category::class);
            $parent = null;
            if (! empty($data['parent_uuid'])) {
                $parent = Category::where('record_type', 1)->where('uuid', $data['parent_uuid'])->lockForUpdate()->first();
                if ($parent === null) {
                    throw ValidationException::withMessages(['parent_uuid' => 'Cette catégorie parente est indisponible.']);
                }
            }
            if (Category::withTrashed()->where('record_type', 1)->where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé par une catégorie.']);
            }
            $category = new Category;
            $category->forceFill(['record_type' => 1, 'parent_id' => $parent?->id, 'name' => $data['name'],
                'slug' => $data['slug'], 'description' => $data['description'] ?? null,
                'position' => 0, 'is_active' => true])->save();
            activity()->causedBy($actor)->performedOn($category)->event('category_created')
                ->withProperties(['uuid' => $category->uuid])->log('Catégorie créée.');
        }, 3);
    }
}
