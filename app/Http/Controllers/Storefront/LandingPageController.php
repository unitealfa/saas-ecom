<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Users\User as TenantUser;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Storefront\LandingPagePresenter;
use App\Services\Tenant\Storefront\PublicCatalog;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Response;
use Stancl\Tenancy\Resolvers\DomainTenantResolver;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LandingPageController extends Controller
{
    public function show(string $slug, LandingPagePresenter $presenter): Response
    {
        $this->assertVerifiedDomain();
        $page = $presenter->resolve($slug);

        return response()->view('storefront.landing-pages.show', $presenter->data($page))->header('Cache-Control', 'no-store');
    }

    public function salesTerms(
        \App\Services\Tenant\Shop\ShopProfileCatalog $profiles,
        \App\Services\Tenant\Storefront\PublicCatalog $catalog,
        \App\Services\Tenant\Storefront\AppearanceService $appearance,
    ): Response
    {
        $this->assertVerifiedDomain();
        $page = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT)->where('type', 'sales-terms')
            ->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now())->firstOrFail();
        $text = trim((string) ($page->content['text'] ?? ''));
        abort_if($text === '', 404);

        return response()->view('storefront.sales-terms.show', [
            'page' => $page,
            'terms' => $text,
            'termsVersion' => hash('sha256', $text),
            'profile' => $profiles->publicProfile(),
            'categories' => $catalog->navigation(),
            'templates' => \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('storefront_appearances')
                ? $appearance->publishedSnapshot()['configuration'] ?? [] : [],
        ])->header('Cache-Control', 'no-store');
    }

    public function image(string $page, string $media, PublicCatalog $catalog): StreamedResponse
    {
        $this->assertVerifiedDomain();
        $contentPage = ContentPage::where('uuid', $page)->firstOrFail();
        $tenantActor = auth('tenant')->user();
        $previewAllowed = ! $contentPage->trashed() && $tenantActor instanceof TenantUser
            && (TenantAccess::allows($tenantActor, 'shop.storefront.content.update')
                || TenantAccess::allows($tenantActor, 'shop.storefront.media.update'));
        $public = $contentPage->is_published && $contentPage->published_at?->lte(now())
            && $catalog->visibleProducts()->whereKey($contentPage->product_id)->exists()
            && app(\App\Services\Tenant\Storefront\LandingPageManager::class)->publicLinkAllowed($contentPage);
        abort_unless($public || $previewAllowed, 404);
        $image = Media::where('uuid', $media)->where('model_type', $contentPage->getMorphClass())->where('model_id', $contentPage->id)
            ->where('collection_name', 'landing-page')->where('visibility', MediaVisibilityEnum::PUBLIC->value)->where('disk', 'local')->firstOrFail();
        $imageReferenced = $previewAllowed || str_contains((string) ($contentPage->content['html'] ?? ''), $image->uuid);
        abort_unless($imageReferenced
            && preg_match('~\Ashops/'.preg_quote((string) tenant()->uuid, '~').'/landing-pages/'.preg_quote((string) $contentPage->uuid, '~').'/[a-f0-9-]{36}\.(?:jpg|png|webp)\z~D', $image->storage_key) === 1
            && in_array($image->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($image->storage_key), 404);
        $path = $disk->path($image->storage_key);
        $hash = hash_file('sha256', $path);
        abort_unless(is_string($hash) && is_string($image->file_hash) && hash_equals($image->file_hash, $hash)
            && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === $image->mime_type, 404);

        return $disk->response($image->storage_key, null, ['Content-Type' => $image->mime_type,
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'no-store']);
    }

    private function assertVerifiedDomain(): void
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless($domain instanceof Domain && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);
    }
}
