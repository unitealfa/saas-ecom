<?php

namespace App\Models\Tenant\Storefront;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

#[Fillable(['content_page_id', 'version', 'snapshot'])]
final class ContentPageRevision extends Model
{
    use HasPublicUuid, TenantConnection;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['snapshot' => 'array'];
    }

    /** @return BelongsTo<ContentPage, $this> */
    public function contentPage(): BelongsTo
    {
        return $this->belongsTo(ContentPage::class);
    }
}
