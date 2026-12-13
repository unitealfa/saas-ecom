@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Avis produits" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div><flux:heading size="xl">Avis produits</flux:heading><flux:text>{{ $product->name }}</flux:text></div>
        @if ($errors->any())<flux:callout variant="danger">{{ $errors->first() }}</flux:callout>@endif
        <flux:table :paginate="$reviews"><flux:table.columns><flux:table.column>Auteur</flux:table.column><flux:table.column>Note</flux:table.column><flux:table.column>Avis</flux:table.column><flux:table.column>État</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse ($reviews as $review)<flux:table.row :key="$review->uuid"><flux:table.cell>{{ $review->display_name }}</flux:table.cell><flux:table.cell>{{ $review->note }}/5</flux:table.cell><flux:table.cell class="whitespace-normal">{{ $review->comment }}</flux:table.cell><flux:table.cell>{{ match((int) $review->moderation_status) { 1 => 'En attente', 2 => 'Publié', 3 => 'Masqué', 4 => 'Refusé' } }}</flux:table.cell><flux:table.cell>
                <flux:dropdown><flux:button variant="ghost" size="sm" icon="bars-3" aria-label="Actions" /><flux:menu>
                    @foreach ([2 => 'Publier', 3 => 'Masquer', 4 => 'Refuser'] as $status => $label)
                        @if ((int) $review->moderation_status !== $status)<form method="POST" action="{{ route('tenant.admin.products.reviews.update', [$product->uuid, $review->uuid], false) }}">@csrf @method('PATCH')<input type="hidden" name="expected_status" value="{{ $review->moderation_status }}"><input type="hidden" name="expected_state" value="{{ hash('sha256', json_encode($review, JSON_THROW_ON_ERROR)) }}"><input type="hidden" name="status" value="{{ $status }}"><flux:menu.item as="button" type="submit">{{ $label }}</flux:menu.item></form>@endif
                    @endforeach
                </flux:menu></flux:dropdown>
            </flux:table.cell></flux:table.row>@empty<flux:table.row><flux:table.cell colspan="5">Aucun avis pour ce produit.</flux:table.cell></flux:table.row>@endforelse
        </flux:table.rows></flux:table>
        <flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button>
    </div>
</x-tenant::layouts.app>
