@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Conditions de vente" :shop-name="$shopName">
    @if (session('status'))<div role="status" class="mb-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
    @if ($errors->any())<div role="alert" class="mb-4 rounded-lg border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
    <section class="mx-auto grid max-w-6xl gap-5 min-w-0">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div><flux:heading size="xl">Conditions de vente</flux:heading><flux:text class="mt-1">Les brouillons restent privés. Chaque publication conserve sa version précédente.</flux:text></div>
            <flux:button :href="$canViewPages ? route('tenant.admin.content-pages.index', absolute: false) : route('tenant.dashboard', absolute: false)">Retour</flux:button>
        </header>
        @if ($page?->is_published)
            <p class="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">Une version publique est active : {{ substr(hash('sha256', (string) ($page->content['text'] ?? '')), 0, 12) }}.</p>
        @else
            <p class="rounded-lg border border-zinc-200 p-3 text-sm">Aucune version publique active.</p>
        @endif
        @if ($canManage)
            <form method="post" action="{{ route('tenant.admin.content-pages.sales-terms.update', absolute: false) }}" class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
                @csrf @method('put')
                @if ($page)<input type="hidden" name="expected_version" value="{{ $page->version }}">@endif
                <label class="grid gap-2 text-sm font-semibold">Texte des conditions<textarea name="text" required maxlength="50000" rows="20" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 leading-7 dark:border-zinc-700">{{ old('text', $text) }}</textarea></label>
                @error('text')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                <flux:button type="submit" variant="primary">Enregistrer le brouillon</flux:button>
            </form>
        @endif
        @if ($page && $canPublish)
            @if (! $page->is_published || array_key_exists('draft_text', $page->content))
                <form method="post" action="{{ route('tenant.admin.content-pages.sales-terms.publication', absolute: false) }}" class="flex flex-wrap gap-2">
                    @csrf @method('patch')<input type="hidden" name="expected_version" value="{{ $page->version }}">
                    <input type="hidden" name="action" value="publish">
                    <flux:button type="submit">Publier la version enregistrée</flux:button>
                </form>
            @endif
            @if ($page->is_published)
                <form method="post" action="{{ route('tenant.admin.content-pages.sales-terms.publication', absolute: false) }}" class="flex flex-wrap gap-2">
                    @csrf @method('patch')<input type="hidden" name="expected_version" value="{{ $page->version }}">
                    <input type="hidden" name="action" value="unpublish">
                    <flux:button type="submit">Dépublier</flux:button>
                </form>
            @endif
        @endif
        @if ($page?->is_published)
            <a class="text-sm underline" href="{{ route('tenant.storefront.sales-terms', absolute: false) }}" target="_blank">Ouvrir la version publique</a>
        @endif
    </section>
</x-tenant::layouts.app>
