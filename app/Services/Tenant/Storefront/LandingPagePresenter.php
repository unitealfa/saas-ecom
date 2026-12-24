<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Storefront\ContentPageUrl;
use App\Services\Tenant\Shop\ShopProfileCatalog;

final class LandingPagePresenter
{
    public function __construct(
        private readonly ShopProfileCatalog $profiles,
        private readonly PublicCatalog $catalog,
        private readonly OrderFormPreparation $form,
        private readonly LandingPageMarkup $markup,
        private readonly AppearanceService $appearance,
        private readonly TemplateRegistry $templates,
    ) {}

    public function resolve(string $slug): ContentPage
    {
        abort_unless(tenancy()->initialized, 403);
        $page = ContentPage::where('page_kind', ContentPageKindEnum::SALES)->where('slug', $slug)->first();
        if ($page === null) {
            $url = ContentPageUrl::where('slug', $slug)->with('contentPage')->firstOrFail();
            $page = $url->contentPage;
        }

        abort_unless($page instanceof ContentPage && $page->is_published && $page->published_at?->lte(now())
            && $this->catalog->visibleProducts()->whereKey($page->product_id)->exists()
            && app(LandingPageManager::class)->publicLinkAllowed($page, $slug), 404);

        return $page;
    }

    /** @return array<string, mixed> */
    public function data(ContentPage $page, bool $preview = false): array
    {
        abort_unless(tenancy()->initialized && $page->page_kind === ContentPageKindEnum::SALES, 404);
        $profile = $this->profiles->publicProfile();
        $productVisible = $this->catalog->visibleProducts()->whereKey($page->product_id)->exists();
        abort_unless($preview || $productVisible, 404);
        $orderForm = $productVisible ? $this->form->definition($page->product->uuid, $profile['currency'] ?? 'DZD', true) : null;
        if ($orderForm !== null) {
            // A landing page owns its editorial content and images independently.
            unset($orderForm['product']['images'], $orderForm['product']['description'],
                $orderForm['product']['short_description'], $orderForm['product']['brand'], $orderForm['product']['reviews_url']);
        }
        $segments = $this->markup->segments($page, $preview);
        // The social preview also belongs to this landing page, never to the product gallery.
        $socialImage = preg_match('~<img\b[^>]*\ssrc="(/_aydra/landing-media/[a-f0-9-]{36}/[a-f0-9-]{36})"~i', $segments['before'].$segments['after'], $match) === 1
            ? $match[1] : null;

        $headerId = ! $preview && \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('storefront_appearances')
            ? $this->appearance->published()['header'] : 'classic';
        $cartHeaderStyle = $this->templates->forDisplay('header', $headerId)['style'];

        return [
            'cartHeaderStyle' => $cartHeaderStyle,
            'page' => $page, 'segments' => $segments, 'profile' => $profile, 'socialImage' => $socialImage,
            'orderForm' => $orderForm, 'product' => $orderForm['product'] ?? null,
            'preview' => $preview,
        ];
    }
}
