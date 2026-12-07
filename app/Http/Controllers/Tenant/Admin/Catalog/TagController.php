<?php

namespace App\Http\Controllers\Tenant\Admin\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Catalog\StoreTagRequest;
use App\Http\Requests\Tenant\Catalog\UpdateTagRequest;
use App\Models\Tenant\Catalog\Tag;
use App\Services\Tenant\Catalog\TagCreator;
use App\Services\Tenant\Catalog\TagEditor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TagController extends Controller
{
    public function create(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('create', Tag::class);

        return view('tenant.pages.admin.tags.create');
    }

    public function store(StoreTagRequest $request, TagCreator $creator): RedirectResponse
    {
        $creator->create($request->user('tenant'), $request->validated());

        return to_route('tenant.admin.tags.create')->with('status', 'Étiquette créée.');
    }

    public function index(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('update', Tag::class);
        $value = $request->query('search', '');
        $search = is_string($value) ? mb_substr($value, 0, 100) : '';
        $tags = Tag::when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '\\%_').'%'))
            ->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('tenant.pages.admin.tags.index', compact('tags', 'search'));
    }

    public function edit(Request $request, string $tag, TagEditor $editor): View
    {
        Gate::forUser($request->user('tenant'))->authorize('update', Tag::class);
        $tag = Tag::where('uuid', $tag)->firstOrFail();

        return view('tenant.pages.admin.tags.edit', ['tag' => $tag, 'expectedState' => $editor->state($tag)]);
    }

    public function update(UpdateTagRequest $request, string $tag, TagEditor $editor): RedirectResponse
    {
        $editor->update($request->user('tenant'), $tag, $request->validated());

        return to_route('tenant.admin.tags.index')->with('status', 'Étiquette modifiée.');
    }
}
