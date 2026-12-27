<?php

namespace App\Models\Tenant\Shipping;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

final class CustomerShippingRate extends Model
{
    use TenantConnection;

    protected $table = 'shipping_rates';
    protected $guarded = ['id'];
}
