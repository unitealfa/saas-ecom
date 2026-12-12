<?php

namespace App\Models\Tenant\Storefront;

use App\Models\Tenant\Media\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

class AppearanceMedia extends Model
{
    use TenantConnection;

    protected $table = 'storefront_appearance_media';

    protected $guarded = ['*'];

    /** @return BelongsTo<AppearancePage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(AppearancePage::class, 'page_id');
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class)->withTrashed();
    }
}
