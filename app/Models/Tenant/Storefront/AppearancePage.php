<?php

namespace App\Models\Tenant\Storefront;

use App\Concerns\HasPublicUuid;
use App\Models\Tenant\Catalog\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

class AppearancePage extends Model
{
    use HasPublicUuid, TenantConnection;

    protected $table = 'storefront_appearance_pages';

    protected $guarded = ['*'];

    /** @return BelongsTo<Appearance, $this> */
    public function appearance(): BelongsTo
    {
        return $this->belongsTo(Appearance::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    /** @return HasMany<AppearanceMedia, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(AppearanceMedia::class, 'page_id')->orderBy('position');
    }
}
