<?php

namespace App\Models\Tenant\Storefront;

use App\Concerns\HasPublicUuid;
use App\Enums\Tenant\Storefront\AppearanceState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/** @property AppearanceState $state */
class Appearance extends Model
{
    use HasPublicUuid, TenantConnection;

    protected $table = 'storefront_appearances';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['state' => AppearanceState::class, 'version' => 'integer'];
    }

    /** @return HasMany<AppearancePage, $this> */
    public function pages(): HasMany
    {
        return $this->hasMany(AppearancePage::class, 'appearance_id');
    }
}
