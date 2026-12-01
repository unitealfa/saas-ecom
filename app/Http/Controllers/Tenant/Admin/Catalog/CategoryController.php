<?php

namespace App\Http\Controllers\Tenant\Admin\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Catalog\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class CategoryController extends Controller
{
    public function __invoke(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Category::class);
        $value = $request->query('search', '');
        $search = is_string($value) ? mb_substr($value, 0, 100) : '';
        $categories = Category::query()->where('record_type', 1)->with('parent')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '\\%_').'%'))
            ->orderBy('position')->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('tenant.pages.admin.categories.index', compact('categories', 'search'));
    }
}
