<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Storefront\AppearanceState;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\AppearanceMedia;
use App\Models\Tenant\Storefront\AppearancePage;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AppearanceService
{
    private const array TEMPLATE_FIELDS = ['header_template', 'footer_template', 'home_template', 'category_template', 'cart_template'];

    public function __construct(private readonly TemplateRegistry $templates) {}

    /** @return array{header: string, footer: string, page: string, title: ?string, body: ?string} */
    public function published(?int $categoryId = null): array
    {
        $this->assertTenant();
        $appearance = Appearance::where('state', AppearanceState::PUBLISHED->value)->first();
        $page = null;
        if ($categoryId !== null) {
            Category::whereKey($categoryId)->where('record_type', 1)->where('is_active', true)->firstOrFail();
        }
        if ($appearance !== null) {
            $page = $appearance->pages()->where('category_id', $categoryId)->first();
        }

        return [
            'header' => $appearance->header_template ?? 'classic',
            'footer' => $appearance->footer_template ?? 'classic',
            'cart' => $appearance->cart_template ?? 'classic',
            'page' => $categoryId === null ? ($appearance->home_template ?? 'classic')
                : ($page->template ?? $appearance->category_template ?? 'classic'),
            'title' => $page?->title,
            'body' => $page?->body,
        ];
    }

    /** @return list<array{url: string, alt: string}> */
    public function publishedImages(?int $categoryId = null): array
    {
        $this->assertTenant();
        $shop = Shop::where('singleton', 1)->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
        $appearance = Appearance::where('state', AppearanceState::PUBLISHED->value)->first();
        $page = $appearance?->pages()->where('category_id', $categoryId)->first();
        if ($page === null) {
            return [];
        }

        return array_values($page->images()->whereHas('media', fn ($query) => $query->whereNull('deleted_at')
            ->where('model_type', $shop->getMorphClass())->where('model_id', $shop->id)
            ->where('collection_name', 'storefront-image')->where('disk', 'local')
            ->where('visibility', MediaVisibilityEnum::PRIVATE->value))
            ->with('media')->get()->map(fn (AppearanceMedia $link): array => [
                'url' => route('tenant.storefront.appearance-image', ['page' => $page->uuid, 'media' => $link->media->uuid], absolute: false),
                'alt' => $link->media->alt_text ?? '',
            ])->all());
    }

    /** @return array{configuration: array<string, mixed>, images: list<array{url: string, alt: string}>} */
    public function publishedSnapshot(?int $categoryId = null): array
    {
        $this->assertTenant();

        return DB::connection('tenant')->transaction(function () use ($categoryId): array {
            $published = Appearance::where('state', AppearanceState::PUBLISHED->value)->sharedLock()->first();
            if ($published === null) {
                return ['configuration' => ['header' => 'classic', 'footer' => 'classic', 'page' => 'classic', 'title' => null, 'body' => null], 'images' => []];
            }

            return ['configuration' => $this->published($categoryId), 'images' => $this->publishedImages($categoryId)];
        });
    }

    public function initialize(): void
    {
        $this->assertTenant();
        DB::connection('tenant')->transaction(function (): void {
            $this->lockShop();
            foreach (AppearanceState::cases() as $state) {
                if (! Appearance::where('state', $state->value)->exists()) {
                    (new Appearance)->forceFill(['state' => $state])->save();
                }
            }
        }, 3);
    }

    public function prepareMediaPage(User $actor, int $expectedVersion, ?string $categoryUuid): void
    {
        $this->assertTenant();
        Validator::make(['category' => $categoryUuid], ['category' => ['nullable', 'uuid']])->validate();
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $categoryUuid): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update'), 403);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $category = $categoryUuid === null ? null : Category::where('uuid', $categoryUuid)
                ->where('record_type', 1)->where('is_active', true)->lockForUpdate()->firstOrFail();
            if (! $draft->pages()->where('category_id', $category?->id)->exists()) {
                (new AppearancePage)->forceFill(['appearance_id' => $draft->id, 'category_id' => $category?->id,
                    'page_key' => $category->uuid ?? 'home'])->save();
                $draft->forceFill(['version' => $draft->version + 1])->save();
            }
        }, 3);
    }

    /** @param array<string, mixed> $templates */
    public function updateDraftTemplates(User $actor, int $expectedVersion, array $templates): void
    {
        $this->assertTenant();
        if (array_diff(array_keys($templates), self::TEMPLATE_FIELDS) !== []) {
            throw ValidationException::withMessages(['templates' => 'Template non disponible.']);
        }
        foreach ($templates as $field => $template) {
            if (! is_string($template)) {
                throw ValidationException::withMessages(['templates' => 'Template non disponible.']);
            }
            $family = match ($field) {
                'header_template' => 'header', 'footer_template' => 'footer',
                'home_template' => 'home', 'category_template' => 'category', 'cart_template' => 'cart',
                default => throw ValidationException::withMessages(['templates' => 'Template non disponible.']),
            };
            $this->templates->resolve($family, $template);
        }
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $templates): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            foreach (array_keys($templates) as $field) {
                $permission = match ($field) {
                    'header_template' => 'shop.storefront.header.update',
                    'footer_template' => 'shop.storefront.footer.update',
                    default => 'shop.storefront.templates.update',
                };
                abort_unless(TenantAccess::allows($actor, $permission), 403);
            }
            abort_if($templates === [], 422);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $draft->forceFill([...$templates, 'version' => $draft->version + 1])->save();
        }, 3);
    }

    public function updateDraftContent(User $actor, int $expectedVersion, ?string $categoryUuid, ?string $title, ?string $body): void
    {
        $this->assertTenant();
        if ($categoryUuid !== null && ($title !== null || $body !== null)) {
            throw ValidationException::withMessages(['category' => 'Le nom et la description sont gérés dans les catégories.']);
        }
        Validator::make(['category' => $categoryUuid, 'title' => $title, 'body' => $body], [
            'category' => ['nullable', 'uuid'], 'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:10000'],
        ])->validate();
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $categoryUuid, $title, $body): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.content.update'), 403);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $category = $categoryUuid === null ? null : Category::where('uuid', $categoryUuid)
                ->where('record_type', 1)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $page = $draft->pages()->where('category_id', $category?->id)->lockForUpdate()->first();
            if ($page === null) {
                $page = new AppearancePage;
                $page->forceFill(['appearance_id' => $draft->id, 'category_id' => $category?->id,
                    'page_key' => $category->uuid ?? 'home']);
            }
            $page->forceFill(['title' => $title, 'body' => $body])->save();
            $draft->forceFill(['version' => $draft->version + 1])->save();
        }, 3);
    }

    public function updateCategoryTemplate(User $actor, int $expectedVersion, string $categoryUuid, ?string $template): void
    {
        $this->assertTenant();
        Validator::make(['category' => $categoryUuid, 'template' => $template], [
            'category' => ['required', 'uuid'], 'template' => ['nullable', 'string'],
        ])->validate();
        if ($template !== null) {
            $this->templates->resolve('category', $template);
        }
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $categoryUuid, $template): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.templates.update'), 403);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $category = Category::where('uuid', $categoryUuid)->where('record_type', 1)
                ->lockForUpdate()->firstOrFail();
            $page = $draft->pages()->where('category_id', $category->id)->lockForUpdate()->first();
            if ($page === null) {
                $page = new AppearancePage;
                $page->forceFill(['appearance_id' => $draft->id, 'category_id' => $category->id, 'page_key' => $category->uuid]);
            }
            $page->forceFill(['template' => $template])->save();
            $draft->forceFill(['version' => $draft->version + 1])->save();
        }, 3);
    }

    public function resetDraftPage(User $actor, int $expectedVersion, ?string $categoryUuid): void
    {
        $this->assertTenant();
        Validator::make(['category' => $categoryUuid], ['category' => ['nullable', 'uuid']])->validate();
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion, $categoryUuid): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.media.update')
                && ($categoryUuid !== null || TenantAccess::allows($actor, 'shop.storefront.content.update')), 403);
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $category = $categoryUuid === null ? null : Category::where('uuid', $categoryUuid)
                ->where('record_type', 1)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $page = $draft->pages()->where('category_id', $category?->id)->lockForUpdate()->first();
            if ($page !== null) {
                AppearanceMedia::where('page_id', $page->id)->delete();
                if ($categoryUuid === null) {
                    $page->forceFill(['title' => null, 'body' => null])->save();
                }
            }
            $draft->forceFill(['version' => $draft->version + 1])->save();
        }, 3);
    }

    public function discardDraft(User $actor, int $expectedVersion): void
    {
        $this->assertTenant();
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion): void {
            $this->lockShop();
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            foreach (['shop.storefront.content.update', 'shop.storefront.media.update', 'shop.storefront.templates.update',
                'shop.storefront.header.update', 'shop.storefront.footer.update'] as $permission) {
                abort_unless(TenantAccess::allows($actor, $permission), 403);
            }
            $draft = Appearance::where('state', AppearanceState::DRAFT->value)->lockForUpdate()->firstOrFail();
            $published = Appearance::where('state', AppearanceState::PUBLISHED->value)->lockForUpdate()->firstOrFail();
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            $oldPages = $draft->pages()->lockForUpdate()->get();
            AppearanceMedia::whereIn('page_id', $oldPages->pluck('id'))->delete();
            $draft->pages()->delete();
            foreach ($published->pages()->with(['images', 'category'])->get() as $source) {
                if ($source->category_id !== null && ($source->category === null || $source->category->trashed())) {
                    continue;
                }
                $page = new AppearancePage;
                $page->forceFill(['appearance_id' => $draft->id, 'category_id' => $source->category_id,
                    'page_key' => $source->page_key, 'template' => $source->template,
                    'title' => $source->title, 'body' => $source->body])->save();
                foreach ($source->images as $image) {
                    (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $image->media_id,
                        'position' => $image->position])->save();
                }
            }
            $fields = array_values(array_filter(self::TEMPLATE_FIELDS, fn (string $field): bool => $field !== 'cart_template' || isset($published->{$field})));
            $draft->forceFill([...$published->only($fields), 'version' => $draft->version + 1])->save();
        }, 3);
    }

    private function assertTenant(): void
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
    }

    private function lockShop(): Shop
    {
        $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);

        return $shop;
    }
}
