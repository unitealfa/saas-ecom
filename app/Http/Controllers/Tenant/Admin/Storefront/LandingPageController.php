<?php

namespace App\Http\Controllers\Tenant\Admin\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Storefront\ManageLandingPageUrlRequest;
use App\Http\Requests\Tenant\Storefront\StoreLandingPageImageRequest;
use App\Http\Requests\Tenant\Storefront\StoreLandingPageRequest;
use App\Http\Requests\Tenant\Storefront\UpdateLandingPageRequest;
use App\Http\Requests\Tenant\Storefront\SaveSalesTermsRequest;
use App\Http\Requests\Tenant\Storefront\PublishSalesTermsRequest;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Users\User;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Storefront\LandingPageManager;
use App\Services\Tenant\Storefront\LandingPagePresenter;
use App\Services\Tenant\Storefront\LandingPageTemplates;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class LandingPageController extends Controller
{
    public function salesTerms(Request $request): View
    {
        $actor = $this->actor($request);
        $canManage = TenantAccess::allows($actor, 'shop.storefront.content.update');
        $canPublish = TenantAccess::allows($actor, 'shop.storefront.publish');
        $canViewPages = $canManage || TenantAccess::allows($actor, 'shop.storefront.view')
            || TenantAccess::allows($actor, 'shop.storefront.media.update');
        abort_unless($canViewPages || $canPublish, 403);
        $page = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT->value)->where('type', 'sales-terms')->first();
        $text = (string) ($page?->content['draft_text'] ?? $page?->content['text'] ?? '');
        return view('tenant.pages.admin.content-pages.sales-terms', compact('page', 'text', 'canManage', 'canPublish', 'canViewPages'));
    }

    public function saveSalesTerms(SaveSalesTermsRequest $request, LandingPageManager $manager): RedirectResponse
    {
        $manager->saveSalesTerms($this->actor($request), $request->validated());
        return to_route('tenant.admin.content-pages.sales-terms')->with('status', 'Brouillon enregistré. Publiez-le pour le rendre visible.');
    }

    public function publishSalesTerms(PublishSalesTermsRequest $request, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validated();
        $manager->publishSalesTerms($this->actor($request), (int) $data['expected_version'], $data['action'] === 'publish');
        return to_route('tenant.admin.content-pages.sales-terms')->with('status', $data['action'] === 'publish'
            ? 'Conditions de vente publiées.' : 'Conditions de vente dépubliées.');
    }

    public function index(Request $request, LandingPageManager $manager): View
    {
        $actor = $this->actor($request);
        $manager->assertCanView($actor);
        $pages = ContentPage::withTrashed()->where('page_kind', ContentPageKindEnum::SALES->value)->with('product:id,uuid,name')->withCount('additionalUrls')
            ->orderByDesc('updated_at')->paginate(15);

        return view('tenant.pages.admin.content-pages.index', ['pages' => $pages, 'quota' => $manager->quotaSummary(),
            'canManage' => TenantAccess::allows($actor, 'shop.storefront.content.update')]);
    }

    public function create(Request $request, LandingPageManager $manager, LandingPageTemplates $templates): View
    {
        $actor = $this->actor($request);
        $manager->assertCanManage($actor);
        $allTemplates = $templates->all();
        $templateKey = $request->query('template');
        $templateKey = is_string($templateKey) && isset($allTemplates[$templateKey]) ? $templateKey : 'blank';

        $productCounts = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)
            ->selectRaw('product_id, COUNT(*) AS total')->groupBy('product_id')->pluck('total', 'product_id');

        return view('tenant.pages.admin.content-pages.create', [
            'quota' => $manager->quotaSummary(), 'productCounts' => $productCounts,
            'products' => Product::whereNull('quota_disabled_at')->where('status', '<>', PublicationStatusEnum::ARCHIVED->value)
                ->orderBy('name')->get(['id', 'uuid', 'name', 'slug', 'status']),
            'templates' => $allTemplates, 'template' => $allTemplates[$templateKey], 'templateKey' => $templateKey,
        ]);
    }

    public function store(StoreLandingPageRequest $request, LandingPageManager $manager): RedirectResponse
    {
        $page = $manager->create($this->actor($request), $request->validated());

        return to_route('tenant.admin.content-pages.edit', $page->uuid)->with('status', 'Landing Page créée en brouillon.');
    }

    public function edit(Request $request, string $page, LandingPageManager $manager, LandingPageTemplates $templates): View
    {
        $actor = $this->actor($request);
        $manager->assertCanView($actor);
        $contentPage = ContentPage::withTrashed()->where('page_kind', ContentPageKindEnum::SALES->value)->with('product')->where('uuid', $page)->firstOrFail();
        $canManageMedia = TenantAccess::allows($actor, 'shop.storefront.media.update');
        $media = $canManageMedia ? Media::where('model_type', $contentPage->getMorphClass())->where('model_id', $contentPage->id)
            ->where('collection_name', 'landing-page')->orderBy('position')->get() : collect();

        $product = $contentPage->product;
        $productFacts = [];
        if ($product && TenantAccess::allows($actor, 'shop.storefront.content.update')) {
            $db = \Illuminate\Support\Facades\DB::connection('tenant');
            $variants = $product->variants()->where('is_active', true)->get(['id', 'label']);
            $options = $db->table('variant_option_values as v')
                ->join('product_options as a', 'a.id', '=', 'v.option_id')
                ->join('product_options as b', 'b.id', '=', 'v.value_id')
                ->where('v.product_id', $product->id)->where('a.product_id', $product->id)
                ->where('b.product_id', $product->id)->whereColumn('b.parent_id', 'a.id')
                ->whereNull('a.deleted_at')->whereNull('b.deleted_at')
                ->whereIn('v.variant_id', $variants->modelKeys())->distinct()->get(['a.name as option', 'b.name as value']);
            $productFacts = [
                'nom' => $product->name, 'marque' => $product->brand,
                'description_courte' => $product->short_description, 'description' => $product->description,
                'avantages' => $product->benefits, 'unite' => $product->sale_unit,
                'categorie' => $db->table('categories')->where('id', $product->category_id)->whereNull('deleted_at')->value('name'),
                'personnalisation' => $product->allows_customization ? $product->customization_instructions : null,
                'options_actives' => $options->groupBy('option')->map(fn ($items) => $items->pluck('value')->values())->all(),
                'variantes_actives' => $variants->pluck('label')->filter()->values()->all(),
            ];
        }

        return view('tenant.pages.admin.content-pages.edit', [
            'productFacts' => $productFacts,
            'templates' => $templates->all(), 'page' => $contentPage, 'quota' => $manager->quotaSummary(), 'media' => $media,
            'withinQuota' => $manager->pageWithinQuota($contentPage),
            'productPageCount' => ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)
                ->where('product_id', $contentPage->product_id)->count(),
            'canManage' => TenantAccess::allows($actor, 'shop.storefront.content.update'),
            'canManageMedia' => $canManageMedia,
            'canPublish' => TenantAccess::allows($actor, 'shop.storefront.publish'),
            'canPreview' => TenantAccess::allows($actor, 'shop.storefront.preview'),
        ]);
    }

    public function update(UpdateLandingPageRequest $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $manager->update($this->actor($request), $page, $request->validated());

        return to_route('tenant.admin.content-pages.edit', $page)->with('status', 'Landing Page enregistrée.');
    }

    public function publication(Request $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:publish,unpublish']]);
        $manager->publish($this->actor($request), $page, (int) $data['expected_version'], $data['action'] === 'publish');

        return to_route('tenant.admin.content-pages.edit', $page)->with('status', $data['action'] === 'publish' ? 'Landing Page publiée.' : 'Landing Page dépubliée.');
    }

    public function archive(Request $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $manager->archive($this->actor($request), $page, (int) $data['expected_version']);

        return to_route('tenant.admin.content-pages.index')->with('status', 'Landing Page archivée.');
    }

    public function restore(Request $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $restored = $manager->restore($this->actor($request), $page, (int) $data['expected_version']);

        return to_route('tenant.admin.content-pages.edit', $restored->uuid)->with('status', 'Landing Page restaurée en brouillon.');
    }

    public function addUrl(ManageLandingPageUrlRequest $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $manager->addUrl($this->actor($request), $page, (int) $request->validated('expected_version'), $request->validated('slug'));

        return to_route('tenant.admin.content-pages.edit', $page)->with('status', 'Adresse publique ajoutée.');
    }

    public function removeUrl(Request $request, string $page, string $url, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $manager->removeUrl($this->actor($request), $page, $url, (int) $data['expected_version']);

        return to_route('tenant.admin.content-pages.edit', $page)->with('status', 'Adresse publique retirée.');
    }

    public function addImage(StoreLandingPageImageRequest $request, string $page, LandingPageManager $manager): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $files = $request->file('images') ?? [$request->file('image')];
        $version = $request->expectsJson() ? (int) $request->validate(['expected_version' => ['required', 'integer', 'min:1']])['expected_version'] : null;
        $manager->addImages($this->actor($request), $page, $files, $version);
        if ($version !== null) {
            return response()->json(['version' => $version + 1])->header('Cache-Control', 'no-store');
        }

        return to_route('tenant.admin.content-pages.edit', $page)
            ->with('status', count($files).' image(s) ajoutée(s) à la bibliothèque.');
    }

    public function removeImage(Request $request, string $page, string $media, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $manager->removeImage($this->actor($request), $page, $media, (int) $data['expected_version']);

        return to_route('tenant.admin.content-pages.edit', $page)->with('status', 'Image retirée de la bibliothèque.');
    }

    public function removeImages(Request $request, string $page, LandingPageManager $manager): RedirectResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'media' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'media.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]);
        $manager->removeImages($this->actor($request), $page, $data['media'], (int) $data['expected_version']);

        return to_route('tenant.admin.content-pages.edit', $page)
            ->with('status', count($data['media']).' image(s) retirée(s) de la bibliothèque.');
    }

    public function preview(Request $request, string $page, LandingPageManager $manager, LandingPagePresenter $presenter): View
    {
        $manager->assertCanPreview($this->actor($request));
        $contentPage = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->where('uuid', $page)->firstOrFail();

        return view('storefront.landing-pages.show', $presenter->data($contentPage, true));
    }

    public function livePreview(Request $request, string $page, LandingPageManager $manager, LandingPagePresenter $presenter, \App\Services\Tenant\Storefront\LandingPageMarkup $markup): \Illuminate\Http\Response
    {
        $manager->assertCanPreview($this->actor($request));
        $contentPage = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->where('uuid', $page)->firstOrFail();
        $manager->assertCanManage($this->actor($request));
        try {
            $data = $request->validate((new UpdateLandingPageRequest)->rules());
            $content = $markup->validate($data['content'], $contentPage);
            $contentPage->forceFill(['content' => $content, 'title' => $data['title'], 'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null, 'indexable' => false]);
            return response()->view('storefront.landing-pages.show', $presenter->data($contentPage, true))->header('Cache-Control', 'no-store');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return response(implode(' ', array_merge(...array_values($exception->errors()))), 422)->header('Content-Type', 'text/plain; charset=UTF-8')->header('Cache-Control', 'no-store');
        }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user('tenant');
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
