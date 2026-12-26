<?php

namespace App\Models\Tenant\Customers;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

class Customer extends Authenticatable
{
    use TenantConnection;

    protected $fillable = ['uuid', 'first_name', 'last_name', 'email', 'phone'];
}
