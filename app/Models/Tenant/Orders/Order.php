<?php

namespace App\Models\Tenant\Orders;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

final class Order extends Model
{
    use TenantConnection;

    protected $table = 'orders';
    protected $guarded = ['id'];
}
