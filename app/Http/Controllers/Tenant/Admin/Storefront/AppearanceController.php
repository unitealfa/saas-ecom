<?php

namespace App\Http\Controllers\Tenant\Admin\Storefront;

use App\Enums\Tenant\Storefront\AppearanceState;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Storefront\Appearance;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Shop\ShopProfileService;
use App\Services\Tenant\Storefront\AppearanceMediaService;
use App\Services\Tenant\Storefront\AppearancePublicationService;
use App\Services\Tenant\Storefront\AppearanceService;
use App\Services\Tenant\Storefront\PublicCatalog;
use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AppearanceController extends Controller
{
    public function __construct(private readonly AppearanceService $appearance, private readonly AppearanceMediaService $media) {}

    public function index(Request $request): View
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['category' => ['nullable', 'uuid']]);
        if (isset($data['category'])) {
            Category::where('uuid', $data['category'])->where('record_type', 1)->where('is_active', true)->firstOrFail();
        }

        return $this->screen('Vue de la boutique', $data['category'] ?? 'home');
    }

    public function templates(Request $request): View
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['page' => ['nullable', 'string', 'max:36']]);
        $selection = $data['page'] ?? 'home';
        if (! in_array($selection, ['home', 'category-default'], true)) {
            abort_unless(Str::isUuid($selection), 404);
            Category::where('record_type', 1)->where('uuid', $selection)->firstOrFail();
        }

        return $this->screen('Templates', $selection);
    }

    public function categories(Request $request): View
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $search = $request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '';

        return $this->screen('Pages catégories', search: $search);
    }

    public function header(Request $request): View
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['candidate' => ['nullable', 'string', 'max:255']]);
        if (isset($data['candidate'])) {
            app(TemplateRegistry::class)->resolve('header', $data['candidate']);
        }

        return $this->screen('En-tête', layoutCandidate: $data['candidate'] ?? null);
    }

    public function footer(Request $request): View
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['candidate' => ['nullable', 'string', 'max:255']]);
        if (isset($data['candidate'])) {
            app(TemplateRegistry::class)->resolve('footer', $data['candidate']);
        }

        return $this->screen('Pied de page', layoutCandidate: $data['candidate'] ?? null);
    }

    private function screen(string $section, string $selection = 'home', string $search = '', ?string $layoutCandidate = null): View
    {
        $actor = $this->tenantActor();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.view'), 403);
        $shop = app(ShopProfileService::class)->shop();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->first();
        $pages = $draft?->pages()->with('category')->get() ?? collect();
        $query = Category::where('record_type', 1)->orderBy('position')
            ->select(['categories.id', 'categories.parent_id', 'categories.uuid', 'categories.name', 'categories.slug', 'categories.description', 'categories.is_active']);
        if ($section === 'Pages catégories') {
            $query->with('parent:id,name')->addSelect(['public_products_count' => app(PublicCatalog::class)
                ->visibleProducts()->selectRaw('count(*)')->whereColumn('products.category_id', 'categories.id')]);
            if ($search !== '') {
                $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
            }
        }
        $categories = $query->get();
        $selectedCategory = $selection === 'home' ? null : $categories->firstWhere('uuid', $selection);
        $selectedPage = $selection === 'home' ? $pages->firstWhere('page_key', 'home')
            : $pages->first(fn ($page): bool => $page->category?->uuid === $selection);
        $images = $section === 'Vue de la boutique' && $selectedPage !== null && (TenantAccess::allows($actor, 'shop.storefront.preview') || TenantAccess::allows($actor, 'shop.storefront.media.update'))
            ? $this->media->draftImages($actor, $selectedPage->uuid) : [];

        return view('tenant.pages.admin.storefront.index', ['section' => $section, 'shop' => $shop,
            'draft' => $draft, 'pages' => $pages, 'categories' => $categories, 'selectedCategory' => $selectedCategory,
            'selectedPage' => $selectedPage, 'images' => $images,
            'registry' => app(TemplateRegistry::class), 'actor' => $actor, 'selection' => $selection, 'search' => $search,
            'layoutCandidate' => $layoutCandidate]);
    }

    public function initialize(): RedirectResponse
    {
        $actor = $this->tenantActor();
        abort_unless(TenantAccess::canInitializeStorefront($actor), 403);
        $this->appearance->initialize();

        return $this->done();
    }

    public function preview(Request $request, ShopProfileCatalog $profiles, PublicCatalog $catalog): Response
    {
        $actor = $this->tenantActor();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.preview'), 403);
        $data = $request->validate(['category' => ['nullable', 'uuid'], 'candidate' => ['nullable', 'string', 'max:255'],
            'preview_family' => ['nullable', 'in:home,category,header,footer']]);
        $category = empty($data['category']) ? null : Category::where('uuid', $data['category'])
            ->where('record_type', 1)->firstOrFail();
        $candidateFamily = $data['preview_family'] ?? ($category !== null ? 'category' : 'home');
        $family = $category !== null ? 'category' : ($candidateFamily === 'category' ? 'category' : 'home');
        if ($category !== null && $candidateFamily === 'home') {
            abort(422);
        }
        $candidate = $data['candidate'] ?? null;
        if ($candidate !== null) {
            app(TemplateRegistry::class)->resolve($candidateFamily, $candidate);
        }
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->firstOrFail();
        $page = $family === 'category' && $category === null ? null : $draft->pages()->where('category_id', $category?->id)->first();
        $profile = $profiles->publicProfile();
        $images = $page === null ? [] : array_map(fn (array $image): array => [
            'url' => route('tenant.admin.storefront.preview-image', ['page' => $page->uuid, 'media' => $image['uuid']], absolute: false), 'alt' => '', 'uuid' => $image['uuid'],
        ], $this->media->draftImages($actor, $page->uuid));
        $layoutPreview = in_array($candidateFamily, ['header', 'footer'], true) && $candidate !== null ? ['preview_family' => $candidateFamily, 'candidate' => $candidate] : [];
        $previewLinks = function (array $items) use (&$previewLinks, $layoutPreview): array {
            return array_map(function (array $item) use (&$previewLinks, $layoutPreview): array {
                $item['url'] = route('tenant.admin.storefront.preview', ['category' => $item['uuid'], ...$layoutPreview], absolute: false);
                $item['children'] = $previewLinks($item['children']);

                return $item;
            }, $items);
        };
        if ($category !== null) {
            $products = $catalog->products($category, $profile['currency'] ?? 'DZD');
            $products->appends($request->only(['category', 'preview_family', 'candidate']));
        } else {
            $products = [];
        }
        $data = ['profile' => $profile, 'active_page' => $category->uuid ?? 'home', 'categories' => $previewLinks($catalog->navigation()),
            'home_url' => route('tenant.admin.storefront.preview', $layoutPreview, absolute: false),
            'title' => $category ? $category->name : $page?->title, 'body' => $category ? $category->description : ($page->body ?? $profile['description']), 'images' => $images,
            'category' => ['name' => $category->name ?? 'Catégorie'], 'products' => $products];

        return response()->view('storefront.layouts.app', ['data' => $data, 'family' => $family, 'templates' => [
            'header' => $candidateFamily === 'header' && $candidate !== null ? $candidate : $draft->header_template,
            'footer' => $candidateFamily === 'footer' && $candidate !== null ? $candidate : $draft->footer_template,
            'page' => ($layoutPreview === [] ? $candidate : null) ?? ($family === 'home' ? $draft->home_template : ($page->template ?? $draft->category_template)),
        ]])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function previewImage(string $page, string $media): StreamedResponse
    {
        $response = $this->media->draftImage($this->tenantActor(), $page, $media);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function updateTemplates(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'page' => ['required', 'string', 'max:36'], 'template' => ['nullable', 'string', 'max:255']]);
        if (in_array($data['page'], ['home', 'category-default'], true)) {
            $field = $data['page'] === 'home' ? 'home_template' : 'category_template';
            abort_unless(isset($data['template']), 422);
            $this->appearance->updateDraftTemplates($this->tenantActor(), (int) $data['version'], [$field => $data['template']]);
        } else {
            $this->appearance->updateCategoryTemplate($this->tenantActor(), (int) $data['version'], $data['page'], $data['template'] ?? null);
        }

        return redirect()->route('tenant.admin.storefront.templates', ['page' => $data['page']])->with('status', 'Brouillon mis à jour.');
    }

    public function updateHeader(Request $request): RedirectResponse
    {
        return $this->updateSingle($request, 'header_template');
    }

    public function updateFooter(Request $request): RedirectResponse
    {
        return $this->updateSingle($request, 'footer_template');
    }

    private function updateSingle(Request $request, string $field): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'template' => ['required', 'string', 'max:255']]);
        $this->appearance->updateDraftTemplates($this->tenantActor(), (int) $data['version'], [$field => $data['template']]);

        return redirect()->route($field === 'header_template' ? 'tenant.admin.storefront.header' : 'tenant.admin.storefront.footer')
            ->with('status', 'Brouillon mis à jour.');
    }

    public function updateContent(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'], 'body' => ['nullable', 'string', 'max:10000']]);
        $this->appearance->updateDraftContent($this->tenantActor(), (int) $data['version'], $data['category'] ?? null, $data['title'] ?? null, $data['body'] ?? null);

        return $this->done($data['category'] ?? null);
    }

    public function prepareMediaPage(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid']]);
        $this->appearance->prepareMediaPage($this->tenantActor(), (int) $data['version'], $data['category'] ?? null);

        return $this->done($data['category'] ?? null);
    }

    public function updateCategoryTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['required', 'uuid'], 'template' => ['nullable', 'string', 'max:255']]);
        $this->appearance->updateCategoryTemplate($this->tenantActor(), (int) $data['version'], $data['category'], $data['template'] ?? null);

        return $this->done();
    }

    public function addImage(Request $request, string $page): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid'], 'image' => ['required', 'file', 'max:5120']]);
        $this->media->add($this->tenantActor(), (int) $data['version'], $page, $request->file('image'));

        return $this->done($data['category'] ?? null);
    }

    public function replaceImage(Request $request, string $page, string $media): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid'], 'image' => ['required', 'file', 'max:5120']]);
        $this->media->replace($this->tenantActor(), (int) $data['version'], $page, $media, $request->file('image'));

        return $this->done($data['category'] ?? null);
    }

    public function removeImage(Request $request, string $page, string $media): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid']]);
        $this->media->remove($this->tenantActor(), (int) $data['version'], $page, $media);

        return $this->done($data['category'] ?? null);
    }

    public function reorderImages(Request $request, string $page): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid'], 'images' => ['present', 'array'], 'images.*' => ['required', 'uuid', 'distinct']]);
        $this->media->reorder($this->tenantActor(), (int) $data['version'], $page, $data['images']);

        return $this->done($data['category'] ?? null);
    }

    public function publish(Request $request, AppearancePublicationService $service): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $service->publish($this->tenantActor(), (int) $data['version']);

        return $this->done();
    }

    public function discard(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->appearance->discardDraft($this->tenantActor(), (int) $data['version']);

        return $this->done();
    }

    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid']]);
        $this->appearance->resetDraftPage($this->tenantActor(), (int) $data['version'], $data['category'] ?? null);

        return $this->done($data['category'] ?? null);
    }

    private function done(?string $category = null): RedirectResponse
    {
        return to_route('tenant.admin.storefront.index', $category === null ? [] : ['category' => $category])->with('status', 'Brouillon mis à jour.');
    }
}
