@php
    $shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name;
@endphp
<x-tenant::layouts.app title="Options et valeurs" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <flux:heading size="xl">Options et valeurs — {{ $product->name }}</flux:heading>
        @foreach ($axes as $axis)
            <div><flux:heading>{{ $axis->name }}</flux:heading><flux:text>{{ ($valuesByAxis[$axis->id] ?? collect())->pluck('name')->join(', ') }}</flux:text></div>
        @endforeach
        <flux:callout>Chaque valeur sera combinée avec les variantes courantes. Les nouvelles variantes commencent avec un stock nul. Les anciennes variantes conservent leur stock et leur historique et sont retirées de la vente.</flux:callout>
        @if ($errors->any())<flux:callout variant="danger">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</flux:callout>@endif
        @php
            $submittedValues = old('values');
            $formValues = is_array($submittedValues) ? array_values(array_filter($submittedValues, 'is_array')) : [];
            if ($formValues === []) {
                $formValues = [['name'=>'', 'code'=>'', 'color'=>'']];
            }
            foreach ($formValues as $index => &$formValue) {
                $formValue['rows'] = [];
                foreach ($variants as $variant) {
                    $formValue['rows'][$variant->uuid] = old('variants.'.$variant->uuid.'.'.$index, ['sku'=>'', 'price'=>'', 'cost'=>'']);
                }
            }
            unset($formValue);
            $emptyRows = $variants->mapWithKeys(fn ($variant) => [$variant->uuid => ['sku'=>'', 'price'=>'', 'cost'=>'']])->all();
        @endphp
        <form method="POST" action="{{ route('tenant.admin.products.options.store', $product->uuid, false) }}" class="space-y-5" x-data="{ values: @js($formValues), emptyRows: @js($emptyRows) }">
            @csrf
            <input type="hidden" name="expected_state" value="{{ old('expected_state', $expectedState) }}">
            <flux:input name="name" label="Nom de l’option *" :value="old('name')" required maxlength="255" placeholder="Taille, couleur…" />
            <div x-data="{ display: @js((string) old('display_type', '1')), labels: {'1':'Liste','2':'Couleurs','3':'Boutons'} }">
                <label id="display-label" class="mb-2 block">Affichage *</label><input type="hidden" name="display_type" :value="display">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down" aria-labelledby="display-label display-value"><span id="display-value" x-text="labels[display]"></span></flux:button><flux:menu>
                    @foreach ([1=>'Liste',2=>'Couleurs',3=>'Boutons'] as $code => $label)<flux:menu.item type="button" x-on:click="display = '{{ $code }}'">{{ $label }}</flux:menu.item>@endforeach
                </flux:menu></flux:dropdown>
            </div>
            <template x-for="(value, index) in values" :key="index">
                <div class="space-y-4 rounded-xl border p-4">
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label>Valeur *<input class="w-full rounded border p-2" x-model="value.name" :name="`values[${index}][name]`" required maxlength="255"></label>
                        <label>Code stable *<input class="w-full rounded border p-2" x-model="value.code" :name="`values[${index}][code]`" required maxlength="255"></label>
                        <label>Couleur hexadécimale<input class="w-full rounded border p-2" x-model="value.color" :name="`values[${index}][color]`" placeholder="#FF0000"></label>
                    </div>
                    @foreach ($variants as $variant)
                        <div class="grid gap-3 sm:grid-cols-4">
                            <span>{{ $variant->label }} / <span x-text="value.name"></span></span>
                            <label>SKU *<input class="w-full rounded border p-2" x-model="value.rows['{{ $variant->uuid }}'].sku" :name="`variants[{{ $variant->uuid }}][${index}][sku]`" required maxlength="255"></label>
                            <label>Prix *<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.rows['{{ $variant->uuid }}'].price" :name="`variants[{{ $variant->uuid }}][${index}][price]`" required></label>
                            <label>Coût *<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.rows['{{ $variant->uuid }}'].cost" :name="`variants[{{ $variant->uuid }}][${index}][cost]`" required></label>
                        </div>
                    @endforeach
                    <flux:button type="button" x-on:click="values.splice(index, 1)" x-show="values.length > 1">Retirer cette valeur</flux:button>
                </div>
            </template>
            <div class="flex flex-wrap gap-3"><flux:button type="button" x-on:click="values.push({name:'',code:'',color:'',rows: JSON.parse(JSON.stringify(emptyRows))})">Ajouter une valeur</flux:button><flux:button type="submit" variant="primary">Créer l’option et les variantes</flux:button><flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button></div>
        </form>
    </div>
</x-tenant::layouts.app>
