<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\UpdateProductPublicationRequest;
use App\Services\Tenant\Products\ProductPublication;
use Illuminate\Http\RedirectResponse;

final class ProductPublicationController extends Controller
{
    public function __invoke(UpdateProductPublicationRequest $request, string $product, ProductPublication $publication): RedirectResponse
    {
        $publication->change($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.edit', $product)->with('status', $request->validated('action') === 'publish' ? 'Produit publié.' : 'Produit retiré de la vente.');
    }
}
