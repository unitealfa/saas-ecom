@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Créer un produit physique" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <flux:heading size="xl">Créer un produit physique</flux:heading>
        <flux:text>Le produit sera enregistré en brouillon avec un stock initial de zéro.</flux:text>
        @if ($errors->any())<flux:callout variant="danger">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach<p>Vos informations sont conservées. Sélectionnez à nouveau les images si nécessaire.</p></flux:callout>@endif
        <form x-ref="productForm" method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.products.store', absolute: false) }}" class="space-y-5" novalidate
            x-data="{
                step: 1, furthest: 1, files: [], primary: 0, busy: false, publish: false, notice: '', review: {}, categoryNames: @js(collect($categories)->pluck('name', 'uuid')->all()), slugEdited: @js((bool) old('slug')),
                validate(number) {
                    const section = this.$refs.productForm.querySelector('[data-step=&quot;' + number + '&quot;]');
                    const invalid = Array.from(section.querySelectorAll('input, textarea')).find(input => !input.checkValidity());
                    if (invalid) { this.step = number; this.$nextTick(() => invalid.reportValidity()); return false; }
                    if (number === 1 &amp;&amp; !new FormData(this.$refs.productForm).get('category_uuid')) { this.step = 1; this.notice = 'Choisissez une catégorie.'; return false; }
                    this.notice = ''; return true;
                },
                next() { if (this.validate(this.step)) { this.step++; this.furthest = Math.max(this.furthest, this.step); this.review = Object.fromEntries(new FormData(this.$refs.productForm).entries()); } },
                sync() { const transfer = new DataTransfer(); this.files.forEach(item => transfer.items.add(item.file)); this.$refs.upload.files = transfer.files; },
                pick(event) {
                    const chosen = Array.from(event.target.files);
                    if (this.files.length + chosen.length > 20 || chosen.some(file => !['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 5242880)) { this.notice = 'Maximum 20 images, JPEG/PNG/WebP, 5 Mo chacune.'; this.sync(); return; }
                    chosen.forEach(file => this.files.push({file, url: URL.createObjectURL(file), alt: ''})); this.sync(); this.notice = '';
                },
                remove(index) { URL.revokeObjectURL(this.files[index].url); this.files.splice(index, 1); if (this.primary === index) this.primary = 0; else if (index &lt; this.primary) this.primary--; this.sync(); },
                move(index, offset) { const target = index + offset; if (target &lt; 0 || target >= this.files.length) return; const item = this.files.splice(index, 1)[0]; this.files.splice(target, 0, item); if (this.primary === index) this.primary = target; else if (this.primary === target) this.primary = index; this.sync(); },
                save(event) { if (this.busy) return; if (this.step !== 4) { this.next(); return; } for (let i = 1; i &lt;= 3; i++) { if (!this.validate(i)) return; } this.busy = true; this.$nextTick(() => event.target.submit()); },
                destroy() { this.files.forEach(item => URL.revokeObjectURL(item.url)); }
            }" @submit.prevent="save($event)">
            @csrf
            <input type="hidden" name="publish" :value="publish ? '1' : '0'">
            <ol class="grid grid-cols-2 gap-2 sm:grid-cols-4" aria-label="Étapes de création">
                @foreach ([1=>'Informations',2=>'Images',3=>'Prix et référence',4=>'Vérification'] as $number=>$label)
                    <li><button type="button" class="w-full rounded-lg border border-indigo-200 p-3 text-left dark:border-indigo-800" :class="step === {{ $number }} ? 'bg-indigo-100 font-semibold dark:bg-indigo-900' : ''" :aria-current="step === {{ $number }} ? 'step' : null" :disabled="furthest < {{ $number }}" @click="step = {{ $number }}; review = Object.fromEntries(new FormData($el.closest('form')).entries())">{{ $number }}. {{ $label }}</button></li>
                @endforeach
            </ol>
            <p x-cloak x-show="notice" x-text="notice" role="alert" class="text-red-700 dark:text-red-300"></p>
            <section data-step="1" x-show="step === 1" class="space-y-5 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            <flux:heading size="lg">Présentez votre produit</flux:heading>
            <flux:error name="quota" />
            <flux:input name="name" label="Nom " :value="old('name')" @input="if (!slugEdited) $refs.slug.value = $event.target.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')" required maxlength="255" />
            <flux:input name="slug" x-ref="slug" @input="slugEdited = true" label="Slug " :value="old('slug')" required maxlength="255" pattern="[a-z0-9]+(-[a-z0-9]+)*" description="Généré depuis le nom et modifiable. Lettres minuscules, chiffres et tirets." />
            @php($selectedCategory = collect($categories)->firstWhere('uuid', old('category_uuid')))
            @if (count($categories) === 0)
                <flux:callout variant="warning">
                    Aucune catégorie n’est disponible dans cette boutique. Une catégorie est nécessaire pour créer un produit.
                    @can('create', \App\Models\Tenant\Catalog\Category::class)
                        <a href="{{ route('tenant.admin.categories.create', absolute: false) }}" class="underline">Créer une catégorie</a>
                    @endcan
                </flux:callout>
            @endif
            <div x-data="{ value: $el.dataset.value, label: $el.dataset.label }" data-value="{{ old('category_uuid', '') }}" data-label="{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}">
                <label id="category-label" class="mb-2 block text-sm font-medium">Catégorie </label>
                <input type="hidden" name="category_uuid" :value="value" value="{{ old('category_uuid', '') }}">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="category-label category-value"><span id="category-value" x-text="label">{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}</span></flux:button>
                    <flux:menu>
                        @foreach ($categories as $category)
                            <flux:menu.item type="button" data-value="{{ $category['uuid'] }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $category['name'] }} ({{ $category['slug'] }})</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            </div>
            <flux:error name="category_uuid" />
            <flux:textarea name="description" label="Description">{{ old('description') }}</flux:textarea>
            <flux:input name="brand" label="Marque" :value="old('brand')" maxlength="255" />
            <flux:textarea name="short_description" label="Description courte">{{ old('short_description') }}</flux:textarea>
            <div class="space-y-3 rounded-xl border border-indigo-200 p-4 dark:border-indigo-800" x-data="{ enabled: @js((bool) old('allows_customization', false)) }">
                <flux:heading>Personnalisation</flux:heading>
                <input type="hidden" name="allows_customization" value="0">
                <flux:checkbox name="allows_customization" value="1" x-model="enabled" label="Autoriser un texte libre" :checked="(bool) old('allows_customization', false)" />
                <div x-show="enabled"><flux:textarea name="customization_instructions" label="Instructions pour le client" description="Facultatif. Par exemple : Écrivez le prénom à imprimer.">{{ old('customization_instructions') }}</flux:textarea></div>
            </div>
            <flux:input name="sale_unit" label="Unité de vente " :value="old('sale_unit', 'pièce')" required maxlength="255" />
            </section>
            <section data-step="2" x-cloak x-show="step === 2" class="space-y-5 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
                <flux:heading size="lg">Images du produit</flux:heading><flux:text>Facultatif. Choisissez l’image principale et ajustez l’ordre avant l’enregistrement.</flux:text>
                @can('images', \App\Models\Tenant\Products\Product::class)
                    <label class="block space-y-2"><span>Choisir des images</span><input x-ref="upload" type="file" name="images[]" multiple accept="image/jpeg,image/png,image/webp" @change="pick($event)" class="block w-full rounded-lg border border-indigo-200 p-3 dark:border-indigo-800"><span class="block text-sm">JPEG, PNG ou WebP · 5 Mo par image · 5 000 pixels par côté maximum.</span></label>
                    <input type="hidden" name="primary_image" :value="files.length ? primary : ''">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"><template x-for="(item, index) in files" :key="item.url"><div class="space-y-3 rounded-lg border border-indigo-200 p-3 dark:border-indigo-800">
                        <img :src="item.url" :alt="item.alt" class="aspect-square w-full rounded-lg object-cover">
                        <label class="block text-sm">Texte alternatif<input :name="'image_alt[' + index + ']'" x-model="item.alt" maxlength="2000" class="mt-1 w-full rounded border border-indigo-200 bg-transparent p-2 dark:border-indigo-800"></label>
                        <label class="flex items-center gap-2 text-sm"><input type="radio" name="primary_choice" :checked="primary === index" @change="primary = index">Image principale</label>
                        <div class="flex flex-wrap gap-2"><button type="button" @click="move(index, -1)" :disabled="index === 0" class="rounded border px-2 py-1 text-sm">Avancer</button><button type="button" @click="move(index, 1)" :disabled="index === files.length - 1" class="rounded border px-2 py-1 text-sm">Reculer</button><button type="button" @click="remove(index)" class="rounded border px-2 py-1 text-sm">Retirer</button></div>
                    </div></template></div>
                @else <flux:text>Votre compte ne dispose pas du droit d’ajouter des images. Vous pouvez continuer sans image.</flux:text> @endcan
            </section>
            <section data-step="3" x-cloak x-show="step === 3" class="space-y-5 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            <flux:heading size="lg">Prix et référence</flux:heading>
            <flux:text>Après création, ouvrez « Options » sur la fiche produit pour ajouter autant d’options que nécessaire (taille, couleur, puissance…), puis gérer les combinaisons.</flux:text>
            <flux:input name="sku" label="Référence SKU *" :value="old('sku')" required maxlength="255" />
            <flux:input type="number" name="sale_price" label="Prix de vente *" :value="old('sale_price')" min="0" step="0.01" required />
            <flux:input type="number" name="unit_cost" label="Coût unitaire *" :value="old('unit_cost')" min="0" step="0.01" required />
            </section>
            <section data-step="4" x-cloak x-show="step === 4" class="space-y-5 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
                <flux:heading size="lg">Vérifiez avant d’enregistrer</flux:heading>
                <div><flux:text>Catégorie</flux:text><span x-text="categoryNames[review.category_uuid] || ''"></span></div>
                <dl class="grid gap-4 sm:grid-cols-2"><div><dt class="text-sm">Produit</dt><dd class="font-medium" x-text="review.name"></dd></div><div><dt class="text-sm">SKU</dt><dd x-text="review.sku"></dd></div><div><dt class="text-sm">Prix de vente</dt><dd x-text="review.sale_price"></dd></div><div><dt class="text-sm">Coût unitaire</dt><dd x-text="review.unit_cost"></dd></div><div><dt class="text-sm">Images</dt><dd x-text="files.length"></dd></div></dl>
                <div><flux:text>Personnalisation</flux:text><span x-text="review.allows_customization === '1' ? 'Autorisée' : 'Désactivée'"></span></div>
                <flux:text>Le stock initial est nul. La vitrine actuelle ne propose pas encore de catalogue produits.</flux:text>
            </section>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-indigo-200 pt-5 dark:border-indigo-800">
                <div><flux:button type="button" x-show="step > 1" @click="step--" x-bind:disabled="busy">Précédent</flux:button></div>
                <div class="flex flex-wrap gap-3"><flux:button type="button" x-show="step !== 4" @click="next()">Continuer</flux:button>
                    <flux:button type="submit" variant="primary" x-cloak x-show="step === 4" @click="publish = false" x-bind:disabled="busy">Créer en brouillon</flux:button>
                    @can('publish', \App\Models\Tenant\Products\Product::class)<flux:button type="submit" x-cloak x-show="step === 4" @click="publish = true" x-bind:disabled="busy">Créer et publier</flux:button>@endcan
                </div>
            </div>
        </form>
    </div>
</x-tenant::layouts.app>
