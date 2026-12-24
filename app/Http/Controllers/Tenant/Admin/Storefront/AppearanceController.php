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
use Illuminate\Http\JsonResponse;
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

    public function templates(Request $request): View|RedirectResponse
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['page' => ['nullable', 'string', 'max:36']]);
        $selection = $data['page'] ?? 'home';
        if ($selection === 'category-default') {
            return redirect()->route('tenant.admin.storefront.templates', ['page' => 'home']);
        }
        if ($selection !== 'home') {
            abort_unless(Str::isUuid($selection), 404);
            Category::where('record_type', 1)->where('uuid', $selection)->where('is_active', true)->firstOrFail();
        }

        return $this->screen('Templates', $selection);
    }

    public function categories(Request $request): RedirectResponse
    {
        abort_unless(TenantAccess::allows($this->tenantActor(), 'shop.storefront.view'), 403);
        $data = $request->validate(['category' => ['nullable', 'uuid']]);
        if (isset($data['category'])) {
            Category::where('uuid', $data['category'])->where('record_type', 1)->where('is_active', true)->firstOrFail();
        }

        return redirect()->route('tenant.admin.storefront.index', $data);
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

    private function screen(string $section, string $selection = 'home', ?string $layoutCandidate = null): View
    {
        $actor = $this->tenantActor();
        abort_unless(TenantAccess::allows($actor, 'shop.storefront.view'), 403);
        $shop = app(ShopProfileService::class)->shop();
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->first();
        $published = Appearance::where('state', AppearanceState::PUBLISHED->value)->first();
        $pages = $draft?->pages()->with('category')->get() ?? collect();
        $query = Category::where('record_type', 1)->orderBy('position')
            ->select(['categories.id', 'categories.parent_id', 'categories.uuid', 'categories.name', 'categories.slug', 'categories.description', 'categories.is_active']);
        $categories = $query->get();
        $selectedCategory = $selection === 'home' ? null : $categories->firstWhere('uuid', $selection);
        $selectedPage = $selection === 'home' ? $pages->firstWhere('page_key', 'home')
            : $pages->first(fn ($page): bool => $page->category?->uuid === $selection);
        $publishedPage = $section === 'Vue de la boutique' && $published !== null
            ? $published->pages()->where('category_id', $selectedCategory?->id)->with('images.media')->first() : null;
        $images = $section === 'Vue de la boutique' && $selectedPage !== null && (TenantAccess::allows($actor, 'shop.storefront.preview') || TenantAccess::allows($actor, 'shop.storefront.media.update'))
            ? $this->media->draftImages($actor, $selectedPage->uuid) : [];

        $canPreviewLayout = in_array($section, ['En-tête', 'Pied de page'], true) && $published !== null
            && TenantAccess::allows($actor, 'shop.storefront.preview');
        $layoutProfile = $canPreviewLayout ? app(ShopProfileCatalog::class)->publicProfile() : [];
        $layoutNavigation = $canPreviewLayout ? app(PublicCatalog::class)->navigation() : [];

        return view('tenant.pages.admin.storefront.index', ['section' => $section, 'shop' => $shop,
            'draft' => $draft, 'published' => $published, 'pages' => $pages, 'categories' => $categories, 'selectedCategory' => $selectedCategory,
            'selectedPage' => $selectedPage, 'publishedPage' => $publishedPage, 'images' => $images,
            'registry' => app(TemplateRegistry::class), 'actor' => $actor, 'selection' => $selection,
            'layoutCandidate' => $layoutCandidate, 'layoutProfile' => $layoutProfile, 'layoutNavigation' => $layoutNavigation]);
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
            'preview_family' => ['nullable', 'in:home,category,header,footer'], 'editor' => ['nullable', 'boolean'],
            'template_preview' => ['nullable', 'boolean']]);
        $category = empty($data['category']) ? null : Category::where('uuid', $data['category'])
            ->where('record_type', 1)->where('is_active', true)->firstOrFail();
        $candidateFamily = $data['preview_family'] ?? ($category !== null ? 'category' : 'home');
        $family = $category !== null ? 'category' : ($candidateFamily === 'category' ? 'category' : 'home');
        if ($category !== null && $candidateFamily === 'home') {
            abort(422);
        }
        $candidate = $data['candidate'] ?? null;
        if ($candidate !== null) {
            app(TemplateRegistry::class)->resolve($candidateFamily, $candidate);
        }
        $templatePreview = (bool) ($data['template_preview'] ?? false);
        abort_if($templatePreview && ((bool) ($data['editor'] ?? false) || ! in_array($candidateFamily, ['home', 'category', 'header', 'footer'], true)), 422);
        abort_if($templatePreview && $family === 'category' && $category === null, 422);
        $snapshot = $templatePreview ? $this->appearance->publishedSnapshot($category?->id) : null;
        $draft = Appearance::where('state', AppearanceState::DRAFT->value)->firstOrFail();
        $page = $templatePreview || ($family === 'category' && $category === null) ? null : $draft->pages()->where('category_id', $category?->id)->first();
        $editor = (bool) ($data['editor'] ?? false);
        $layout = $editor ? (Appearance::where('state', AppearanceState::PUBLISHED->value)->first() ?? $draft) : $draft;
        $layoutPage = $editor && $category !== null ? $layout->pages()->where('category_id', $category->id)->first() : $page;
        $profile = $profiles->publicProfile();
        $images = $snapshot !== null ? $snapshot['images'] : ($page === null ? [] : array_map(fn (array $image): array => [
            'url' => route('tenant.admin.storefront.preview-image', ['page' => $page->uuid, 'media' => $image['uuid']], absolute: false), 'alt' => '', 'uuid' => $image['uuid'],
        ], $this->media->draftImages($actor, $page->uuid)));
        $layoutPreview = in_array($candidateFamily, ['header', 'footer'], true) && $candidate !== null ? ['preview_family' => $candidateFamily, 'candidate' => $candidate] : [];
        $previewParameters = $editor ? ['editor' => 1, ...$layoutPreview] : $layoutPreview;
        $homeParameters = $previewParameters;
        if ($templatePreview) {
            $previewParameters = ['template_preview' => 1, ...$layoutPreview];
            $homeParameters = $previewParameters;
            if ($candidate !== null && $candidateFamily === 'home') {
                $homeParameters += ['preview_family' => 'home', 'candidate' => $candidate];
            }
            if ($candidate !== null && $candidateFamily === 'category') {
                $previewParameters += ['preview_family' => 'category', 'candidate' => $candidate];
            }
        }
        $previewLinks = function (array $items) use (&$previewLinks, $previewParameters): array {
            return array_map(function (array $item) use (&$previewLinks, $previewParameters): array {
                $item['url'] = route('tenant.admin.storefront.preview', ['category' => $item['uuid'], ...$previewParameters], absolute: false);
                $item['children'] = $previewLinks($item['children']);

                return $item;
            }, $items);
        };
        if ($category !== null) {
            $products = $catalog->products($category, $profile['currency'] ?? 'DZD');
            $products->appends($request->only(['category', 'preview_family', 'candidate', 'editor', 'template_preview']));
        } else {
            $products = [];
        }
        $data = ['profile' => $profile, 'active_page' => $category->uuid ?? 'home', 'categories' => $previewLinks($catalog->navigation()),
            'home_url' => route('tenant.admin.storefront.preview', $homeParameters, absolute: false),
            'title' => $category ? $category->name : ($snapshot !== null ? $snapshot['configuration']['title'] : $page?->title),
            'body' => $category ? $category->description : (($snapshot !== null ? $snapshot['configuration']['body'] : $page?->body) ?? $profile['description']), 'images' => $images,
            'category' => $family === 'category' ? ['name' => $category->name ?? 'Catégorie'] : null, 'products' => $products];

        return response()->view('storefront.layouts.app', ['data' => $data, 'family' => $family, 'templates' => [
            'header' => $candidateFamily === 'header' && $candidate !== null ? $candidate : ($snapshot !== null ? $snapshot['configuration']['header'] : $layout->header_template),
            'footer' => $candidateFamily === 'footer' && $candidate !== null ? $candidate : ($snapshot !== null ? $snapshot['configuration']['footer'] : $layout->footer_template),
            'page' => ($layoutPreview === [] ? $candidate : null) ?? ($snapshot !== null ? $snapshot['configuration']['page'] : ($family === 'home' ? $layout->home_template : ($layoutPage->template ?? $layout->category_template))),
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
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'published_version' => ['required', 'integer', 'min:1'], 'page' => ['required', 'string', 'max:36'], 'template' => ['nullable', 'string', 'max:255']]);
        if ($data['page'] === 'cart') {
            $choice = $request->validate(['template' => ['required', 'string', 'max:255'], 'replace_draft' => ['sometimes', 'accepted']]);
            app(AppearancePublicationService::class)->applyTemplate(
                $this->tenantActor(), (int) $data['version'], (int) $data['published_version'],
                'cart_template', $choice['template'], replaceDraft: isset($choice['replace_draft']),
            );

            return redirect()->to(route('tenant.admin.storefront.templates', ['page' => 'home']).'#cart-templates')
                ->with('status', 'Modèle du panier appliqué.');
        }
        if (in_array($data['page'], ['home', 'category-default'], true)) {
            $field = $data['page'] === 'home' ? 'home_template' : 'category_template';
            abort_unless(isset($data['template']), 422);
            app(AppearancePublicationService::class)->applyTemplate($this->tenantActor(), (int) $data['version'], (int) $data['published_version'], $field, $data['template']);
        } else {
            app(AppearancePublicationService::class)->applyTemplate($this->tenantActor(), (int) $data['version'], (int) $data['published_version'], 'category_override', $data['template'] ?? null, $data['page']);
        }

        return redirect()->route('tenant.admin.storefront.templates', ['page' => $data['page']])->with('status', 'Template appliqué.');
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
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'published_version' => ['required', 'integer', 'min:1'], 'template' => ['required', 'string', 'max:255'], 'replace_draft' => ['sometimes', 'accepted']]);
        app(AppearancePublicationService::class)->applyTemplate($this->tenantActor(), (int) $data['version'], (int) $data['published_version'], $field, $data['template'], replaceDraft: isset($data['replace_draft']));

        return redirect()->route($field === 'header_template' ? 'tenant.admin.storefront.header' : 'tenant.admin.storefront.footer')
            ->with('status', 'Template appliqué.');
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
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'published_version' => ['required', 'integer', 'min:1'], 'category' => ['required', 'uuid'], 'template' => ['nullable', 'string', 'max:255']]);
        app(AppearancePublicationService::class)->applyTemplate($this->tenantActor(), (int) $data['version'], (int) $data['published_version'], 'category_override', $data['template'] ?? null, $data['category']);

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

    public function publish(Request $request, AppearancePublicationService $service): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'published_version' => ['required', 'integer', 'min:1'], 'category' => ['nullable', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'], 'body' => ['nullable', 'string', 'max:10000'],
            'content_present' => ['required', 'boolean'], 'images_present' => ['required', 'boolean'], 'images' => ['sometimes', 'array'],
            'images.*' => ['required', 'uuid', 'distinct'], 'new_images' => ['sometimes', 'array'],
            'new_images.*' => ['required', 'file', 'max:5120']]);
        $uploads = $request->file('new_images', []);
        abort_unless(is_array($uploads), 422);
        abort_if(! (bool) $data['images_present'] && ($uploads !== [] || isset($data['images'])), 422);
        $service->publishPage($this->tenantActor(), (int) $data['version'], (int) $data['published_version'], $data['category'] ?? null,
            $data['title'] ?? null, $data['body'] ?? null, (bool) $data['images_present'] ? ($data['images'] ?? []) : null,
            $uploads, (bool) $data['content_present']);

        $parameters = empty($data['category']) ? [] : ['category' => $data['category']];
        if ($request->expectsJson()) {
            $request->session()->flash('status', 'Page publiée.');

            return response()->json(['message' => 'Page publiée.',
                'redirect' => route('tenant.admin.storefront.index', $parameters, absolute: false)]);
        }

        return redirect()->route('tenant.admin.storefront.index', $parameters)
            ->with('status', 'Page publiée.');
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
