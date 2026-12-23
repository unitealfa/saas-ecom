@php
    $shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name;
@endphp
<x-tenant::layouts.app title="Options et valeurs" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div class="space-y-2">
            <flux:heading size="xl">Options et variantes — {{ $product->name }}</flux:heading>
            <flux:text>Ajoutez les options une par une (par exemple Taille, Couleur puis Puissance). Chaque nouvelle option multiplie les combinaisons des variantes encore disponibles.</flux:text>
            <flux:text>Décochez les combinaisons que vous ne souhaitez pas proposer. Les variantes existantes et leurs stocks, images, promotions et historiques restent conservés.</flux:text>
        </div>
        @if ($errors->any())
            <flux:callout variant="danger" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</flux:callout>
        @endif
        @foreach ($axes as $axis)
            @php
                $axisValues = ($valuesByAxis[$axis->id] ?? collect())->map(fn ($value): array => [
                    'uuid' => $value->uuid, 'name' => $value->name, 'code' => $value->identity_code,
                    'color' => $value->color_hex ?? '',
                ])->values();
                $bases = $extensionBases[$axis->uuid] ?? [];
                $emptyVariantRows = collect($bases)->mapWithKeys(fn (array $base): array => [$base['uuid'] => ['sku' => '', 'price' => '', 'cost' => '', 'is_active' => true]])->all();
            @endphp
            <section class="space-y-4 rounded-xl border p-5" aria-labelledby="option-{{ $axis->uuid }}">
                <flux:heading id="option-{{ $axis->uuid }}">{{ $axis->name }}</flux:heading>
                <flux:text>Les valeurs retirées sont archivées et leurs variantes actives sont désactivées. Leur stock, leurs images, promotions et historiques restent conservés.</flux:text>
                <form method="POST" action="{{ route('tenant.admin.products.options.update', $product->uuid, false) }}"
                    class="space-y-4" x-data="{ values: @js($axisValues), newValues: [], bases: @js($bases), emptyRows: @js($emptyVariantRows) }">
                    @csrf @method('PUT')
                    <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                    <input type="hidden" name="axis_uuid" value="{{ $axis->uuid }}">
                    <div class="grid gap-3 sm:grid-cols-3">
                        <flux:input name="name" label="Nom de l’option" :value="$axis->name" required maxlength="255" />
                        <flux:input name="position" label="Ordre" type="number" min="0" :value="$axis->position" required />
                        <label class="space-y-1"><span class="block text-sm">Affichage public</span>
                            <select name="display_type" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">
                                @foreach ([1 => 'Liste déroulante', 2 => 'Pastilles de couleur', 3 => 'Boutons'] as $type => $label)
                                    <option value="{{ $type }}" @selected((int) $axis->display_type === $type)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="space-y-3">
                        <flux:heading size="lg">Valeurs — glisser avec les commandes de position</flux:heading>
                        <template x-for="(value, index) in values" :key="value.uuid">
                            <div class="grid items-end gap-3 rounded-lg border p-3 sm:grid-cols-5">
                                <input type="hidden" :name="`values[${index}][uuid]`" x-model="value.uuid">
                                <label>Nom<input class="w-full rounded border p-2" x-model="value.name" :name="`values[${index}][name]`" required maxlength="255"></label>
                                <label>Code stable<input class="w-full rounded border p-2" x-model="value.code" :name="`values[${index}][code]`" required maxlength="255"></label>
                                <label>Couleur HEX<input class="w-full rounded border p-2" x-model="value.color" :name="`values[${index}][color]`" placeholder="#FF0000"></label>
                                <div class="flex gap-2">
                                    <flux:button type="button" size="sm" x-on:click="if (index > 0) [values[index - 1], values[index]] = [values[index], values[index - 1]]" x-bind:disabled="index === 0">Monter</flux:button>
                                    <flux:button type="button" size="sm" x-on:click="if (index < values.length - 1) [values[index + 1], values[index]] = [values[index], values[index + 1]]" x-bind:disabled="index === values.length - 1">Descendre</flux:button>
                                </div>
                                <flux:button type="button" variant="danger" size="sm" x-on:click="values.splice(index, 1)" x-bind:disabled="values.length <= 1">Retirer</flux:button>
                            </div>
                        </template>
                    </div>
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <flux:heading size="lg">Ajouter des valeurs</flux:heading>
                            <flux:button type="button" x-on:click="newValues.push({name:'',code:'',color:'',variants:JSON.parse(JSON.stringify(emptyRows))})">Ajouter une valeur</flux:button>
                        </div>
                        <flux:text>Chaque valeur génère ses combinaisons avec les autres options. Ajustez le SKU, le prix et le coût ici ; laissez la case décochée pour garder une combinaison sans l’afficher au public.</flux:text>
                        <template x-for="(value, index) in newValues" :key="index">
                            <div class="space-y-3 rounded-lg border border-dashed p-4">
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <label>Nom<input class="w-full rounded border p-2" x-model="value.name" :name="`new_values[${index}][name]`" required maxlength="255"></label>
                                    <label>Code stable<input class="w-full rounded border p-2" x-model="value.code" :name="`new_values[${index}][code]`" required maxlength="255"></label>
                                    <label>Couleur HEX<input class="w-full rounded border p-2" x-model="value.color" :name="`new_values[${index}][color]`" placeholder="#FF0000"></label>
                                </div>
                                <template x-for="base in bases" :key="base.uuid">
                                    <div class="grid gap-3 sm:grid-cols-4">
                                        <span x-text="base.label"></span>
                                        <label>SKU<input class="w-full rounded border p-2" x-model="value.variants[base.uuid].sku" :name="`new_values[${index}][variants][${base.uuid}][sku]`" required maxlength="255"></label>
                                        <label>Prix<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.variants[base.uuid].price" :name="`new_values[${index}][variants][${base.uuid}][price]`" required></label>
                                        <label>Coût<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.variants[base.uuid].cost" :name="`new_values[${index}][variants][${base.uuid}][cost]`" required></label>
                                        <label class="flex items-center gap-2 text-sm"><input type="hidden" :name="`new_values[${index}][variants][${base.uuid}][is_active]`" :value="value.variants[base.uuid].is_active ? '1' : '0'"><input type="checkbox" x-model="value.variants[base.uuid].is_active">Disponible à la vente</label>
                                    </div>
                                </template>
                                <flux:button type="button" variant="danger" x-on:click="newValues.splice(index, 1)">Retirer cette nouvelle valeur</flux:button>
                            </div>
                        </template>
                    </div>
                    <flux:button type="submit" variant="primary">Enregistrer l’option</flux:button>
                </form>
            </section>
        @endforeach
        <section class="space-y-4 rounded-xl border p-5">
            <flux:heading size="lg">Créer une option</flux:heading>
            <flux:text>Vous pouvez créer des options libres comme Taille, Couleur ou Puissance. Le stock des nouvelles variantes démarre à zéro ; les variantes remplacées restent dans l’historique.</flux:text>
            <form method="POST" action="{{ route('tenant.admin.products.options.store', $product->uuid, false) }}" class="space-y-5" x-data="{ values: [{name:'',code:'',color:'',rows:@js($emptyRows)}], emptyRows: @js($emptyRows) }">
                @csrf
                <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                <flux:input name="name" label="Nom de l’option" required maxlength="255" placeholder="Taille, couleur, puissance…" />
                <label class="space-y-1"><span class="block text-sm">Affichage public</span><select name="display_type" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"><option value="1">Liste déroulante</option><option value="2">Pastilles de couleur</option><option value="3">Boutons</option></select></label>
                <template x-for="(value, index) in values" :key="index">
                    <div class="space-y-3 rounded-lg border p-4">
                        <div class="grid gap-3 sm:grid-cols-3">
                            <label>Valeur<input class="w-full rounded border p-2" x-model="value.name" :name="`values[${index}][name]`" required maxlength="255"></label>
                            <label>Code stable<input class="w-full rounded border p-2" x-model="value.code" :name="`values[${index}][code]`" required maxlength="255"></label>
                            <label>Couleur HEX<input class="w-full rounded border p-2" x-model="value.color" :name="`values[${index}][color]`" placeholder="#FF0000"></label>
                        </div>
                        @foreach ($variants as $variant)
                            <div class="grid items-end gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700 sm:grid-cols-5"><span>{{ $variant->label }} / <span x-text="value.name"></span>
                                <label>SKU<input class="w-full rounded border p-2" x-model="value.rows['{{ $variant->uuid }}'].sku" :name="`variants[{{ $variant->uuid }}][${index}][sku]`" required maxlength="255"></label>
                                <label>Prix<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.rows['{{ $variant->uuid }}'].price" :name="`variants[{{ $variant->uuid }}][${index}][price]`" required></label>
                                <label>Coût<input class="w-full rounded border p-2" type="number" min="0" step="0.01" x-model="value.rows['{{ $variant->uuid }}'].cost" :name="`variants[{{ $variant->uuid }}][${index}][cost]`" required></label>
                                <label class="flex items-center gap-2 text-sm"><input type="hidden" :name="`variants[{{ $variant->uuid }}][${index}][is_active]`" :value="value.rows['{{ $variant->uuid }}'].is_active ? '1' : '0'"><input type="checkbox" x-model="value.rows['{{ $variant->uuid }}'].is_active">Disponible à la vente</label>
                            </div>
                        @endforeach
                        <flux:button type="button" variant="danger" x-on:click="values.splice(index, 1)" x-bind:disabled="values.length <= 1">Retirer</flux:button>
                    </div>
                </template>
                <div class="flex flex-wrap gap-3"><flux:button type="button" x-on:click="values.push({name:'',code:'',color:'',rows:JSON.parse(JSON.stringify(emptyRows))})">Ajouter une valeur</flux:button><flux:button type="submit" variant="primary">Générer les combinaisons</flux:button><flux:button :href="route('tenant.admin.products.variants', $product->uuid, false)">Gérer les variantes</flux:button><flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button></div>
            </form>
        </section>
        <flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button>
    </div>
</x-tenant::layouts.app>
