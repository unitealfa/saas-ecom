<?php

namespace App\Models\Tenant\Storefront;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

#[Fillable(['content_page_id', 'slug'])]
final class ContentPageUrl extends Model
{
    use HasPublicUuid, TenantConnection;

    /** @return BelongsTo<ContentPage, $this> */
    public function contentPage(): BelongsTo
    {
        return $this->belongsTo(ContentPage::class);
    }
}
