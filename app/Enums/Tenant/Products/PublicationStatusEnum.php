<?php

namespace App\Enums\Tenant\Products;

enum PublicationStatusEnum: int
{
    case DRAFT = 1;
    case PUBLISHED = 2;
    case ARCHIVED = 3;
}
