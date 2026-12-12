<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Tenant\Storefront\AppearanceMediaService;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AppearanceImageController extends Controller
{
    public function __invoke(string $page, string $media, AppearanceMediaService $service): StreamedResponse
    {
        return $service->publishedImage($page, $media);
    }
}
