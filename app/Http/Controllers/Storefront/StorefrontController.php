<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\VerificationStatusEnum;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Models\Tenant\Storefront\ContentPage;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Storefront\AppearanceService;
use App\Services\Tenant\Storefront\PublicCatalog;
use App\Services\Tenant\Storefront\OrderFormPreparation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Resolvers\DomainTenantResolver;

class StorefrontController extends Controller
{
    private const array REDIRECTABLE_METHODS = ['GET', 'HEAD'];

    public function __invoke(Request $request, ShopProfileCatalog $catalog, AppearanceService $appearance, PublicCatalog $products): Response|RedirectResponse
    {
        $domain = DomainTenantResolver::$currentDomain;

        abort_unless(
            $domain instanceof Domain && $domain->verification_status === VerificationStatusEnum::VERIFIED,
            404,
        );

        $primary = $this->primaryToRedirectTo($request, $domain);

        if ($primary !== null) {
            // publicUrl() vient du nom enregistré, jamais de l'en-tête Host de la requête.
            return redirect()->to($primary->publicUrl())->header('Cache-Control', 'no-store');
        }

        $profile = $catalog->publicProfile();
        $available = Schema::connection('tenant')->hasTable('storefront_appearances');
        $snapshot = $available ? $appearance->publishedSnapshot() : null;
        $published = $snapshot['configuration'] ?? null;

        return response()->view('storefront.home', [
            'profile' => $profile,
            'data' => ['profile' => $profile, 'active_page' => 'home', 'categories' => $products->navigation(),
                'images' => $snapshot['images'] ?? [],
                'title' => $published['title'] ?? null, 'body' => $published['body'] ?? $profile['description']],
            'templates' => $published ?? [],
        ]);
    }

    public function category(Request $request, string $slug, ShopProfileCatalog $catalog, AppearanceService $appearance, PublicCatalog $products): Response|RedirectResponse
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless($domain instanceof Domain && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);
        $category = $products->category($slug);
        $primary = $this->primaryToRedirectTo($request, $domain);
        if ($primary !== null) {
            $query = $request->getQueryString();

            return redirect()->to(rtrim($primary->publicUrl(), '/').$request->getPathInfo().($query === null ? '' : '?'.$query))
                ->header('Cache-Control', 'no-store');
        }
        $profile = $catalog->publicProfile();
        $available = Schema::connection('tenant')->hasTable('storefront_appearances');
        $snapshot = $available ? $appearance->publishedSnapshot($category->id) : null;
        $published = $snapshot['configuration'] ?? null;

        return response()->view('storefront.layouts.app', [
            'family' => 'category', 'templates' => $published ?? [],
            'data' => ['profile' => $profile, 'active_page' => $category->uuid, 'category' => ['name' => $category->name],
                'categories' => $products->navigation(), 'title' => $category->name,
                'body' => $category->description, 'images' => $snapshot['images'] ?? [],
                'products' => $products->products($category, $profile['currency'] ?? 'DZD')],
        ]);
    }

    public function productQuote(Request $request, string $product, PublicCatalog $products): JsonResponse
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless($domain instanceof Domain && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);
        $data = $request->validate(['variant' => ['required', 'uuid'], 'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'], 'availability' => ['sometimes', 'boolean']]);

        return response()->json($products->quote($product, $data['variant'], (int) $data['quantity'], (bool) ($data['availability'] ?? false)))->header('Cache-Control', 'no-store');
    }

    public function product(Request $request, string $product, ShopProfileCatalog $catalog, AppearanceService $appearance, PublicCatalog $products, OrderFormPreparation $form): Response|RedirectResponse
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless($domain instanceof Domain && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);
        $primary = $this->primaryToRedirectTo($request, $domain);
        if ($primary !== null) {
            return redirect()->to(rtrim($primary->publicUrl(), '/').$request->getPathInfo())->header('Cache-Control', 'no-store');
        }

        $profile = $catalog->publicProfile();
        $snapshot = Schema::connection('tenant')->hasTable('storefront_appearances') ? $appearance->publishedSnapshot() : null;

        $orderForm = $form->definition($product, $profile['currency'] ?? 'DZD');
        $termsPage = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT)->where('type', 'sales-terms')
            ->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now())->first();
        $salesTerms = $termsPage === null ? null : [
            'url' => route('tenant.storefront.sales-terms'),
            'version' => hash('sha256', (string) ($termsPage->content['text'] ?? '')),
        ];

        return response()->view('storefront.products.show', [
            'profile' => $profile,
            'templates' => $snapshot['configuration'] ?? [],
            'categories' => $products->navigation(),
            'product' => $orderForm['product'],
            'orderForm' => $orderForm,
            'salesTerms' => $salesTerms,
        ]);
    }

    /** Accueil d'un domaine secondaire : renvoie le domaine principal s'il est prêt, sinon null. */
    private function primaryToRedirectTo(Request $request, Domain $domain): ?Domain
    {
        if ($domain->is_primary
            || ! in_array($request->method(), self::REDIRECTABLE_METHODS, true)) {
            return null;
        }

        $primary = Domain::where('tenant_id', $domain->tenant_id)->where('is_primary', true)->first();

        if ($primary === null || $primary->uuid === $domain->uuid) {
            return null;
        }

        return $primary->isReadyAsPrimary() ? $primary : null;
    }
}
