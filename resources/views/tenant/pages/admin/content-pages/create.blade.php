@php
    $shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name;
@endphp
<x-tenant::layouts.app title="Créer une Landing Page" :shop-name="$shopName">
    @if (session('status'))<div role="status" class="mb-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
    @if ($errors->any())<div role="alert" class="mb-4 rounded-lg border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
    <section class="mx-auto grid max-w-[90rem] gap-6 min-w-0">
        <div><flux:button variant="ghost" icon="arrow-left" :href="route('tenant.admin.content-pages.index', absolute: false)">Pages de contenu</flux:button></div>
        <header><flux:heading size="xl">Créer une Landing Page</flux:heading><p class="text-sm font-semibold">Étape 1 sur 2 — Informations générales</p><flux:text class="mt-1">Créez une page de vente indépendante. Le produit lié fournit les prix, variantes, promotions et stock. Votre design et vos images restent indépendants de la fiche produit.</flux:text></header>
        @php
            $shopFull = $quota['page_limit'] !== null && $quota['pages'] >= $quota['page_limit'];
            $canCreate = ! $shopFull && ($quota['urls_per_page'] === null || $quota['urls_per_page'] > 0)
                && $products->contains(fn ($product) => $quota['pages_per_product'] === null || (int) ($productCounts[$product->id] ?? 0) < $quota['pages_per_product']);
        @endphp
        <div class="rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700">
            Pages utilisées : {{ $quota['pages'] }} / {{ $quota['page_limit'] ?? 'illimité' }} · Pages par produit : {{ $quota['pages_per_product'] ?? 'illimité' }} · Adresses par page : {{ $quota['urls_per_page'] ?? 'illimité' }}
            @unless ($canCreate)<p class="mt-2 text-red-600">Aucun emplacement disponible dans votre offre pour les produits actuels.</p>@endunless
        </div>
        <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm dark:border-zinc-700 dark:bg-zinc-800">
            <h2 class="font-semibold">Commencez par un brouillon</h2>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                <li>Choisissez le produit, le titre et l’adresse, puis créez en brouillon.</li>
                <li>Dans l’éditeur, importez toutes vos propres images en une fois.</li>
                <li>Copiez le prompt IA enrichi des informations du produit et des références d’images. Collez les deux blocs HTML/CSS de la page et du formulaire, puis enregistrez et prévisualisez avant publication.</li>
            </ol>
        </div>
        <form method="post" action="{{ route('tenant.admin.content-pages.store', absolute: false) }}" class="grid gap-5 rounded-xl border border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
            @csrf
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="grid gap-1 text-sm font-medium">Produit<select name="product_uuid" required class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"><option value="">Sélectionnez un produit</option>@foreach ($products as $product)@php
    $used = (int) ($productCounts[$product->id] ?? 0);
@endphp
<option value="{{ $product->uuid }}" @selected(old('product_uuid') === $product->uuid) @disabled($quota['pages_per_product'] !== null && $used >= $quota['pages_per_product'])>{{ $product->name }} ({{ $used }} / {{ $quota['pages_per_product'] ?? 'illimité' }})</option>@endforeach</select>@error('product_uuid')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                <label class="grid gap-1 text-sm font-medium">Titre<input name="title" value="{{ old('title') }}" required maxlength="255" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700">@error('title')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                <label class="grid gap-1 text-sm font-medium sm:col-span-2">Adresse principale<input name="slug" value="{{ old('slug') }}" placeholder="ex. offre-speciale" required pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="255" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700">@error('slug')<span class="text-red-600">{{ $message }}</span>@enderror</label>
                <label class="grid gap-1 text-sm font-medium">Titre SEO<input name="meta_title" value="{{ old('meta_title') }}" maxlength="255" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label>
                <label class="grid gap-1 text-sm font-medium">Description SEO<input name="meta_description" value="{{ old('meta_description') }}" maxlength="1000" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label>
            </div>
            <input type="hidden" name="content[template]" value="blank">
            <input type="hidden" name="content[html]" value="&lt;div data-aydra-product-form&gt;&lt;/div&gt;">
            <input type="hidden" name="content[css]" value="">
            @error('content')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            <div class="flex flex-wrap gap-3"><flux:button type="submit" variant="primary" :disabled="! $canCreate">Suivant</flux:button><flux:button :href="route('tenant.admin.content-pages.index', absolute: false)">Annuler</flux:button></div>
        </form>
    </section>
</x-tenant::layouts.app>
