<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\Tenant\Storefront\AppearanceState;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\AppearanceMedia;
use App\Models\Tenant\Storefront\AppearancePage;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AppearancePublicationService
{
    private const array TEMPLATES = ['header_template', 'footer_template', 'home_template', 'category_template'];

    public function __construct(private readonly AppearanceMediaService $media, private readonly TemplateRegistry $templates) {}

    public function publish(User $actor, int $expectedVersion): void
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $expectedVersion): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->sole();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            abort_unless(TenantAccess::allows($actor, 'shop.storefront.publish'), 403);
            $states = Appearance::whereIn('state', [AppearanceState::DRAFT->value, AppearanceState::PUBLISHED->value])
                ->orderBy('state')->lockForUpdate()->get()->keyBy(function (Appearance $item): int {
                    $state = $item->getAttribute('state');
                    if (! $state instanceof AppearanceState) {
                        throw new \LogicException('Invalid storefront appearance state cast.');
                    }

                    return $state->value;
                });
            $draft = $states->get(AppearanceState::DRAFT->value);
            $published = $states->get(AppearanceState::PUBLISHED->value);
            abort_unless($draft instanceof Appearance && $published instanceof Appearance, 409);
            if ($draft->version !== $expectedVersion) {
                throw ValidationException::withMessages(['version' => 'Cette configuration a été modifiée. Rechargez la page.']);
            }
            foreach (['header_template' => 'header', 'footer_template' => 'footer', 'home_template' => 'home', 'category_template' => 'category'] as $field => $family) {
                $this->templates->resolve($family, $draft->{$field});
            }
            $pages = $draft->pages()->orderBy('id')->lockForUpdate()->get();
            $copies = [];
            foreach ($pages as $page) {
                if ($page->category_id !== null) {
                    $category = Category::withTrashed()->whereKey($page->category_id)->where('record_type', 1)
                        ->lockForUpdate()->firstOrFail();
                    if ($category->trashed()) {
                        continue;
                    }
                    abort_unless($page->page_key === $category->uuid, 422);
                }
                Validator::make($page->only(['title', 'body', 'template']), [
                    'title' => ['nullable', 'string', 'max:255'], 'body' => ['nullable', 'string', 'max:10000'],
                    'template' => ['nullable', 'string'],
                ])->validate();
                if ($page->template !== null) {
                    $this->templates->resolve('category', $page->template);
                }
                if ($page->category_id === null) {
                    abort_unless($page->page_key === 'home' && $page->template === null, 422);
                }
                $images = $page->images()->orderBy('id')->lockForUpdate()->get();
                foreach ($images as $image) {
                    $media = Media::whereKey($image->media_id)->lockForUpdate()->firstOrFail();
                    $this->media->assertPublishable($shop, $page, $media);
                }
                $copies[] = [$page, $images];
            }
            $old = $published->pages()->lockForUpdate()->get();
            AppearanceMedia::whereIn('page_id', $old->pluck('id'))->delete();
            $published->pages()->delete();
            foreach ($copies as [$source, $images]) {
                $page = new AppearancePage;
                $page->forceFill(['appearance_id' => $published->id, 'category_id' => $source->category_id,
                    'page_key' => $source->page_key, 'template' => $source->template,
                    'title' => $source->title, 'body' => $source->body])->save();
                foreach ($images as $image) {
                    (new AppearanceMedia)->forceFill(['page_id' => $page->id, 'media_id' => $image->media_id,
                        'position' => $image->position])->save();
                }
            }
            $published->forceFill([...$draft->only(self::TEMPLATES), 'version' => $published->version + 1])->save();
            $draft->forceFill(['version' => $draft->version + 1])->save();
            activity()->causedBy($actor)->performedOn($published)->event('storefront_appearance_published')
                ->withProperties(['draft_version' => $expectedVersion, 'published_version' => $published->version])
                ->log('Apparence de la boutique publiée.');
        }, 3);
    }
}
