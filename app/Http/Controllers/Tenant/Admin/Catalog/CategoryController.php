<?php

namespace App\Http\Controllers\Tenant\Admin\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Catalog\StoreCategoryRequest;
use App\Http\Requests\Tenant\Catalog\UpdateCategoryRequest;
use App\Models\Tenant\Catalog\Category;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Catalog\CategoryCreator;
use App\Services\Tenant\Catalog\CategoryEditor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class CategoryController extends Controller
{
    public function index(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Category::class);
        $value = $request->query('search', '');
        $search = is_string($value) ? mb_substr($value, 0, 100) : '';
        $categories = Category::query()->where('record_type', 1)->with('parent')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '\\%_').'%'))
            ->orderBy('position')->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('tenant.pages.admin.categories.index', compact('categories', 'search'));
    }

    public function create(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('create', Category::class);

        $parents = $this->parents();
        $requestedParent = $request->query('parent', '');
        $initialParent = is_string($requestedParent) && collect($parents)->contains('uuid', $requestedParent) ? $requestedParent : '';

        return view('tenant.pages.admin.categories.create', ['parents' => $parents, 'category' => null, 'initialParent' => $initialParent]);
    }

    public function store(StoreCategoryRequest $request, CategoryCreator $creator): RedirectResponse
    {
        $creator->create($request->user('tenant'), $request->validated());

        return to_route('tenant.admin.categories.index')->with('status', 'Catégorie créée.');
    }

    public function edit(Request $request, string $category, CategoryEditor $editor): View
    {
        Gate::forUser($request->user('tenant'))->authorize('update', Category::class);
        $category = Category::where('record_type', 1)->where('uuid', $category)->with('parent')->firstOrFail();
        $parents = $this->parents();
        if ($category->parent?->trashed()) {
            $parents[] = $category->parent->only(['uuid', 'name', 'slug']);
        }

        return view('tenant.pages.admin.categories.create', [
            'parents' => $parents, 'category' => $category, 'expectedState' => $editor->state($category),
        ]);
    }

    public function update(UpdateCategoryRequest $request, string $category, CategoryEditor $editor): RedirectResponse
    {
        $editor->update($request->user('tenant'), $category, $request->validated());

        return to_route('tenant.admin.categories.index')->with('status', 'Catégorie modifiée.');
    }

    /** @return array<int, array<string, mixed>> */
    private function parents(): array
    {
        $read = fn (): array => Category::query()->where('record_type', 1)
            ->orderBy('name')->get(['uuid', 'name', 'slug'])->toArray();

        $cached = ReferenceCacheGeneration::catalog((new Category)->getConnection(), 'categories', 'parents:v2', $read, $read, tenant()->uuid);

        return ReferenceCacheGeneration::rows($cached) ?? $read();
    }
}
