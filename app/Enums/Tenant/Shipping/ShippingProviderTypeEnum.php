<?php

namespace App\Enums\Tenant\Shipping;

enum ShippingProviderTypeEnum: int
{
    case CARRIER = 1;
    case EMPLOYEE = 2;
    case OWNER = 3;
}
