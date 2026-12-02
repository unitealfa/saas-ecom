<?php

namespace App\Models\Tenant\Catalog;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

final class Tag extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    protected $table = 'categories';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::addGlobalScope('tag', fn (Builder $query) => $query->where('categories.record_type', 2));
    }
}
