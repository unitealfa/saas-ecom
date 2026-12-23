<?php

namespace App\Models\Tenant\Storefront;

use App\Concerns\HasPublicUuid;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Models\Tenant\Products\Product;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/**
 * @property array<string, mixed> $content
 * @property CarbonInterface|null $published_at
 * @property CarbonInterface|null $deleted_at
 */
#[Fillable(['product_id', 'page_kind', 'slug', 'type', 'title', 'content', 'meta_title', 'meta_description', 'canonical_url', 'indexable', 'is_published', 'published_at', 'version'])]
final class ContentPage extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    protected function casts(): array
    {
        return [
            'page_kind' => ContentPageKindEnum::class,
            'content' => 'array',
            'indexable' => 'boolean',
            'is_published' => 'boolean',
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasMany<ContentPageUrl, $this> */
    public function additionalUrls(): HasMany
    {
        return $this->hasMany(ContentPageUrl::class);
    }

    /** @return HasMany<ContentPageRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(ContentPageRevision::class);
    }
}
