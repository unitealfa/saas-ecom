@php
    $cartReady = \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('storefront_appearances', 'cart_template');
    $canApplyCart = $published !== null && $cartReady
        && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update')
        && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
    $currentCart = $published->cart_template ?? 'classic';
    $cartConflict = ($draft->cart_template ?? 'classic') !== $currentCart;
@endphp
<section id="cart-templates" aria-labelledby="cart-models-title" class="space-y-4 rounded-xl border border-zinc-300 bg-white p-5 text-zinc-900 dark:border-zinc-700 dark:bg-zinc-900 dark:text-white">
    <div>
        <h2 id="cart-models-title" class="text-xl font-semibold">Modèles du panier</h2>
        <p class="text-sm text-zinc-600 dark:text-zinc-300">Choisissez la présentation du panier de cette boutique. Les articles et les prix restent inchangés.</p>
    </div>
    @unless ($cartReady)
        <p role="status" class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">La mise à jour du schéma de la boutique est nécessaire pour appliquer un modèle.</p>
    @endunless
    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($registry->forFamily('cart') as $model)
            @php($layout = $model['style']['cart_layout'])
            <article class="flex min-w-0 flex-col gap-3 rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                <div aria-hidden="true" class="h-28 rounded-md bg-zinc-100 p-3">
                    <div class="mb-2 h-2 w-16 rounded bg-zinc-400"></div>
                    @if ($layout === 'sidebar')
                        <div class="grid h-16 grid-cols-3 gap-2">
                            <div class="col-span-2 space-y-2"><div class="h-6 rounded bg-white"></div><div class="h-6 rounded bg-white"></div></div>
                            <div class="rounded bg-zinc-300"></div>
                        </div>
                    @elseif ($layout === 'compact')
                        <div class="divide-y divide-zinc-300 rounded bg-white px-2">
                            @for ($i = 0; $i < 3; $i++)<div class="flex h-5 items-center justify-between"><span class="h-1 w-12 rounded bg-zinc-400"></span><span class="h-1 w-6 rounded bg-zinc-300"></span></div>@endfor
                        </div>
                    @else
                        <div class="mx-auto max-w-40 space-y-1">
                            @for ($i = 0; $i < 2; $i++)<div class="h-5 rounded border border-zinc-300 bg-white"></div>@endfor
                            <div class="h-3 rounded bg-zinc-300"></div>
                        </div>
                    @endif
                </div>
                <h3 class="font-semibold">{{ $model['name'] }}</h3>
                <p class="flex-1 text-sm text-zinc-600 dark:text-zinc-300">{{ $model['description'] }}</p>
                @if ($currentCart === $model['id'])
                    <p class="text-sm font-medium">Modèle publié</p>
                @elseif ($canApplyCart)
                    <form method="POST" action="{{ route('tenant.admin.storefront.templates.update', absolute: false) }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="version" value="{{ $draft->version }}">
                        <input type="hidden" name="published_version" value="{{ $published->version }}">
                        <input type="hidden" name="page" value="cart">
                        <input type="hidden" name="template" value="{{ $model['id'] }}">
                        @if ($cartConflict)
                            <label class="mb-2 flex gap-2 text-sm"><input type="checkbox" name="replace_draft" value="1" required> Remplacer le modèle du brouillon</label>
                        @endif
                        <button type="submit" class="rounded-md border border-current px-3 py-2 text-sm font-medium focus-visible:outline-2">Appliquer ce modèle</button>
                    </form>
                @endif
            </article>
        @endforeach
    </div>
</section>
