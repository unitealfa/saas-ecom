@php
    $canContent = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.content.update');
    $canMedia = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.media.update');
    $canPreview = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview');
    $canPublish = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
    $initialTitle = $selectedPage?->title ?? '';
    $defaultTitle = 'Bienvenue dans '.$shop->shop_name;
    $initialBody = $selectedPage?->body ?? '';
    $defaultBody = $shop->description ?? '';
    $imageItems = array_map(fn ($image) => ['uuid' => $image['uuid'], 'name' => $image['name'], 'width' => $image['width'], 'height' => $image['height'], 'url' => route('tenant.admin.storefront.preview-image', ['page' => $selectedPage->uuid, 'media' => $image['uuid']], absolute: false)], $images);
    $publishedImageIds = $publishedPage?->images->map(fn ($image) => $image->media?->uuid)->filter()->values()->all() ?? [];
    $pendingContent = $canContent && !$selectedCategory && ($publishedPage?->title !== $selectedPage?->title || $publishedPage?->body !== $selectedPage?->body);
    $pendingImages = $canMedia && array_column($images, 'uuid') !== $publishedImageIds;
    $previewUrl = route('tenant.admin.storefront.preview', $selectedCategory ? ['category' => $selectedCategory->uuid, 'editor' => 1] : ['editor' => 1], absolute: false);
    $publishedUrl = $selectedCategory ? route('tenant.storefront.category', $selectedCategory->slug, absolute: false) : route('tenant.home', absolute: false);
    $previewFamily = $selectedCategory ? 'category' : 'home';
    $previewLayout = $published ?? $draft;
    $previewTemplate = $selectedCategory ? (($published !== null ? $publishedPage?->template : $selectedPage?->template) ?? $previewLayout->category_template) : $previewLayout->home_template;
    $previewTemplateName = $registry->forDisplay($previewFamily, $previewTemplate)['name'];
    $categoriesById = $categories->keyBy('id');
    $canSubmit = $published !== null && $canPublish && ($selectedCategory ? $canMedia : ($canContent || $canMedia));
    $pageLabel = $selectedCategory?->name ?? 'Accueil';
@endphp
<div x-data="{
    title: @js(old('title', $initialTitle)), body: @js(old('body', $initialBody)),
    initialTitle: @js($initialTitle), initialBody: @js($initialBody),
    images: @js($imageItems), originalImages: @js($imageItems),
    selected: @js($selection), category: @js($selectedCategory !== null),
    pendingContent: @js($pendingContent), pendingImages: @js($pendingImages), canContent: @js($canContent && !$selectedCategory), canMedia: @js($canMedia), canSubmit: @js($canSubmit),
    viewport: 'desktop', files: [], submitting: false, uncertain: false, error: '', errors: {},
    get contentDirty() { return this.canContent && (this.title !== this.initialTitle || this.body !== this.initialBody) },
    get imagesDirty() { return this.canMedia && (JSON.stringify(this.images) !== JSON.stringify(this.originalImages) || this.files.length > 0) },
    get localDirty() { return this.contentDirty || this.imagesDirty },
    get pending() { return this.pendingContent || this.pendingImages },
    get dirty() { return this.pending || this.localDirty },
    get busy() { return this.submitting || this.uncertain },
    sync() {
        const d = this.$refs.frame?.contentDocument;
        if (!d) return;
        const t = d.querySelector('[data-storefront-preview-title]');
        const b = d.querySelector('[data-storefront-preview-body]');
        if (!this.category && t) t.textContent = this.title || @js('Bienvenue dans '.$shop->shop_name);
        if (!this.category && b) { b.textContent = this.body || @js($shop->description ?? ''); b.hidden = !b.textContent; }
        const box = d.querySelector('[data-storefront-preview-images]');
        if (!box) return;
        const oldImages = [...box.querySelectorAll('[data-storefront-image]')];
        box.querySelectorAll('[data-local-image]').forEach(i => i.remove());
        oldImages.forEach(i => { i.hidden = !this.images.some(item => item.uuid === i.dataset.storefrontImage); });
        this.images.forEach(item => { const node = oldImages.find(i => i.dataset.storefrontImage === item.uuid); if (node) box.append(node); });
        this.files.forEach(file => {
            const i = d.createElement('img'); i.src = file.url; i.alt = file.name;
            i.dataset.localImage = 'true'; i.className = oldImages[0]?.className || 'h-auto w-full rounded-lg object-cover'; box.append(i);
        });
    },
    changePage(next) {
        if (this.busy || next === this.selected) return;
        if (this.localDirty && !confirm('Abandonner les modifications locales de cette page ?')) return;
        this.submitting = true;
        const u = new URL(@js(route('tenant.admin.storefront.index', absolute: false)), location.origin);
        if (next !== 'home') u.searchParams.set('category', next);
        location.assign(u);
    },
    frameLoaded() {
        try {
            this.sync();
            this.$refs.frame.contentDocument.addEventListener('click', e => {
                const a = e.target.closest('a'); if (!a) return;
                const u = new URL(a.href, location.origin);
                const preview = new URL(@js(route('tenant.admin.storefront.preview', absolute: false)), location.origin);
                if (u.origin !== preview.origin || u.pathname !== preview.pathname) { e.preventDefault(); return; }
                const next = u.searchParams.get('category') || 'home';
                if (next !== this.selected) { e.preventDefault(); this.changePage(next); }
            });
        } catch (_) { this.error = 'Aperçu indisponible. Rechargez la page.'; }
    },
    async publish(e) {
        if (!this.canSubmit || !this.dirty || this.busy) return;
        if (this.pending && !confirm('Publier les modifications en attente de cette page uniquement ?')) return;
        this.error = ''; this.errors = {};
        const payload = new FormData(e.target);
        const content = this.pendingContent || this.contentDirty;
        const media = this.pendingImages || this.imagesDirty;
        payload.set('content_present', content ? '1' : '0');
        payload.set('images_present', media ? '1' : '0');
        if (!content) { payload.delete('title'); payload.delete('body'); }
        if (!media) payload.delete('images[]');
        else this.files.forEach(item => payload.append('new_images[]', item.file, item.name));
        this.submitting = true;
        try {
            const response = await fetch(e.target.action, {method: 'POST', credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: payload});
            if (!response.ok) {
                const data = await response.json().catch(() => ({}));
                if (response.status === 422 && data.errors) { this.errors = data.errors; this.error = Object.values(data.errors).flat().join(' '); }
                else if (response.status >= 500) { this.uncertain = true; this.error = 'Résultat incertain. Vérifiez la vitrine puis rechargez avant de réessayer.'; }
                else if (response.status === 413) this.error = 'Les images dépassent la taille totale autorisée par le serveur.';
                else if (response.status === 419 || response.status === 401) this.error = 'Session expirée. Reconnectez-vous avant de publier.';
                else this.error = 'Publication refusée. Vérifiez vos droits et les données saisies.';
                return;
            }
            const data = await response.json();
            const u = new URL(data.redirect, location.origin);
            const expected = new URL(@js(route('tenant.admin.storefront.index', absolute: false)), location.origin);
            if (!data.redirect || u.origin !== expected.origin || u.pathname !== expected.pathname || (u.searchParams.get('category') || 'home') !== this.selected) throw new Error('Unexpected response');
            this.uncertain = true;
            location.assign(u);
        } catch (_) { this.uncertain = true; this.error = 'Statut de publication incertain. Vérifiez la vitrine puis rechargez avant de réessayer.'; }
        finally { this.submitting = false; }
    },
    addFiles(e) {
        this.error = '';
        for (const file of Array.from(e.target.files)) {
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size < 1 || file.size > 5 * 1024 * 1024) { this.error = 'Image non ajoutée : utilisez JPG, PNG ou WebP, 5 Mo maximum par image.'; continue; }
            this.files.push({file, name: file.name, url: URL.createObjectURL(file)});
        }
        e.target.value = ''; this.sync();
    },
    removeFile(i) { URL.revokeObjectURL(this.files[i].url); this.files.splice(i, 1); this.sync(); },
    clearFiles() { this.files.forEach(f => URL.revokeObjectURL(f.url)); this.files = []; },
    moveImage(i, delta) { const j = i + delta; if (j < 0 || j >= this.images.length) return; [this.images[i], this.images[j]] = [this.images[j], this.images[i]]; this.sync(); },
    cancel() { if (!confirm('Annuler les modifications locales de cette page ?')) return; this.title = this.initialTitle; this.body = this.initialBody; this.images = this.originalImages.map(i => ({...i})); this.clearFiles(); this.error = ''; this.sync(); },
    reset() { if (!confirm('Réinitialiser le contenu et les images de cette page ? La vitrine ne changera qu’après publication.')) return; if (!this.category) { this.title = ''; this.body = ''; } this.images = []; this.clearFiles(); this.sync(); },
    async fullScreen() { try { if (document.fullscreenElement) await document.exitFullscreen(); else await this.$refs.previewShell.requestFullscreen(); } catch (_) { this.error = 'Le plein écran n’est pas disponible dans ce navigateur.'; } },
    destroy() { this.clearFiles(); }
}" x-on:beforeunload.window="if (localDirty && !busy) { $event.preventDefault(); $event.returnValue = ''; }"
    class="aydra-editor min-w-0 bg-white text-[#151d1f] dark:bg-[#101010] dark:text-[#f5f5f5]">
    <form method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.storefront.publish', absolute: false) }}" x-on:submit.prevent="publish($event)">
        @csrf
        <input type="hidden" name="version" value="{{ $draft->version }}">
        <input type="hidden" name="published_version" value="{{ $published?->version }}">
        <input type="hidden" name="images_present" value="0">
        <input type="hidden" name="content_present" value="0">
        @if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
        <header class="flex flex-wrap items-center justify-between gap-4 border-b border-[#c6c6ce] px-6 py-4 dark:border-[#303030]">
            <div class="flex min-w-0 flex-wrap items-center gap-4">
                <h1 class="text-2xl font-bold tracking-tight">Vue de la boutique</h1>
                <label class="flex min-w-0 items-center gap-2 rounded-md border border-[#c6c6ce] bg-[#e7eff1] px-3 py-1 dark:border-[#303030] dark:bg-[#1f1f1f]">
                    <flux:icon.globe-alt class="size-4 shrink-0" />
                    <select aria-label="Sélectionner la page" class="max-w-[16rem] min-w-0 border-0 bg-transparent py-1 text-sm font-medium focus:ring-0 dark:bg-[#1f1f1f]" x-bind:disabled="busy" x-on:change="changePage($event.target.value); $event.target.value = selected">
                        <option value="home" @selected($selection === 'home')>Page Accueil</option>
                        @foreach ($categories as $category)
                            @if ($category->is_active)
                                @php
                                    $parents = []; $ancestor = $category;
                                    while ($ancestor->parent_id && !isset($parents[$ancestor->parent_id]) && $categoriesById->has($ancestor->parent_id)) {
                                        $ancestor = $categoriesById->get($ancestor->parent_id);
                                        $parents[$ancestor->id] = $ancestor->name;
                                    }
                                @endphp
                                <option value="{{ $category->uuid }}" @selected($selection === $category->uuid)>Catégorie : {{ implode(' / ', array_reverse($parents)) }}{{ $parents ? ' / ' : '' }}{{ $category->name }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <span role="status" class="text-xs font-medium" x-bind:class="dirty ? 'text-amber-700 dark:text-amber-300' : 'text-green-700 dark:text-green-300'" x-text="submitting ? 'Publication en cours…' : (uncertain ? 'Vérification nécessaire' : (dirty ? 'Modifications non publiées' : 'Version publiée'))"></span>
                <a class="inline-flex items-center gap-1.5 text-sm font-medium text-[#4c6079] hover:underline dark:text-[#e5e5e5]" href="{{ $publishedUrl }}" target="_blank" rel="noopener noreferrer">Voir la version publiée <flux:icon.arrow-top-right-on-square class="size-4" /></a>
            </div>
            @if ($canSubmit)
                <button type="submit" disabled x-bind:disabled="!dirty || busy" class="inline-flex min-h-10 items-center gap-2 rounded-md bg-black px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-[#0e1a38] disabled:cursor-not-allowed disabled:opacity-40 dark:bg-[#ffffff] dark:text-[#000000] dark:hover:bg-[#f5f5f5]">
                    <span x-text="submitting ? 'Publication…' : 'Publier'">Publier</span>
                </button>
            @endif
        </header>
        <div class="flex items-start gap-2 border-b border-[#c6c6ce] bg-[#e7eff1] px-6 py-2.5 text-sm text-[#45464e] dark:border-[#303030] dark:bg-[#1f1f1f] dark:text-[#bcbcbc]">
            <flux:icon.information-circle class="mt-0.5 size-4 shrink-0" />
            <p>Publier enregistre uniquement la page sélectionnée et actualise la vitrine. Les autres pages et templates restent inchangés.</p>
        </div>
        @if (!$canSubmit)<p class="border-b border-[#c6c6ce] px-6 py-3 text-sm text-[#45464e] dark:border-[#303030] dark:text-[#bcbcbc]">{{ $published === null ? 'La version publiée est indisponible.' : 'Vous ne disposez pas des droits nécessaires pour publier cette page.' }}</p>@endif
        <div role="alert" x-cloak x-show="error" class="border-b border-red-200 bg-red-50 px-6 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"><p x-text="error"></p><button type="button" x-show="uncertain" x-on:click="location.reload()" class="mt-2 font-medium underline">Recharger la page</button></div>
        <div class="aydra-editor-grid">
            <section aria-label="Paramètres de la page" class="aydra-editor-controls flex min-w-0 flex-col justify-between gap-8 border-b border-[#c6c6ce] bg-white p-6 dark:border-[#303030] dark:bg-[#101010]">
                <div class="space-y-8">
                    @if ($pendingContent || $pendingImages)
                        <div role="status" class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                            <p class="font-semibold">Modifications antérieures non publiées sur cette page</p>
                            @if ($pendingContent)<p>Titre publié : {{ $publishedPage?->title ?? 'Par défaut' }}</p><p>Texte publié : {{ $publishedPage?->body ?? 'Par défaut' }}</p>@endif
                            @if ($pendingImages)<p>{{ count($publishedImageIds) }} image(s) publiée(s), {{ count($images) }} en attente.</p>@endif
                            <p>Ces différences sont affichées dans l’éditeur. Elles seront incluses uniquement si vous publiez cette page.</p>
                        </div>
                    @endif
                    <div class="space-y-4">
                        <div class="flex items-center justify-between gap-2"><h2 class="text-base font-semibold">Contenu</h2><span class="truncate font-mono text-xs text-[#45464e] dark:text-[#bcbcbc]">{{ $pageLabel }}</span></div>
                        @if ($selectedCategory)
                            <div class="space-y-2 rounded-md border border-[#c6c6ce] p-3 text-sm dark:border-[#303030]"><p class="font-medium">{{ $selectedCategory->name }}</p><p class="whitespace-pre-line text-[#45464e] dark:text-[#bcbcbc]">{{ $selectedCategory->description }}</p>
                                <p class="text-xs text-[#45464e] dark:text-[#bcbcbc]">Le nom et la description proviennent du catalogue.</p>
                                @can('update', \App\Models\Tenant\Catalog\Category::class)<a class="font-medium underline" href="{{ route('tenant.admin.categories.edit', $selectedCategory->uuid, absolute: false) }}">Modifier la catégorie</a>@endcan
                            </div>
                        @else
                            <label class="flex flex-col gap-1.5 text-xs font-medium">Titre
                                <input name="title" maxlength="255" placeholder="{{ $defaultTitle }}" value="{{ old('title', $initialTitle) }}" x-model="title" x-on:input="sync()" x-bind:readonly="busy" @disabled(!$canContent) class="w-full rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm text-[#151d1f] focus:border-black focus:ring-1 focus:ring-black dark:focus:border-white dark:focus:ring-white dark:border-[#303030] dark:bg-[#171717] dark:text-[#f5f5f5]">
                            </label>
                            <p x-cloak x-show="errors.title" x-text="errors.title?.[0]" class="text-xs text-red-700 dark:text-red-300"></p>
                            <label class="flex flex-col gap-1.5 text-xs font-medium">Texte secondaire
                                <textarea name="body" rows="4" maxlength="10000" placeholder="{{ $defaultBody }}" x-model="body" x-on:input="sync()" x-bind:readonly="busy" @disabled(!$canContent) class="w-full resize-y rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm text-[#151d1f] focus:border-black focus:ring-1 focus:ring-black dark:focus:border-white dark:focus:ring-white dark:border-[#303030] dark:bg-[#171717] dark:text-[#f5f5f5]">{{ old('body', $initialBody) }}</textarea>
                            </label>
                            <p x-cloak x-show="errors.body" x-text="errors.body?.[0]" class="text-xs text-red-700 dark:text-red-300"></p>
                        @endif
                    </div>
                    <div class="space-y-4 border-t border-[#c6c6ce] pt-6 dark:border-[#303030]">
                        <div class="flex items-center justify-between"><h2 class="text-base font-semibold">Images</h2>@if ($canMedia || $canPreview)<span class="text-xs text-[#45464e] dark:text-[#bcbcbc]" x-text="images.length + files.length + ' image(s)'"></span>@endif</div>
                        @if ($canMedia || $canPreview)
                            <p x-cloak x-show="!images.length && !files.length" class="rounded-md bg-[#e7eff1] p-3 text-sm text-[#45464e] dark:bg-[#1f1f1f] dark:text-[#bcbcbc]">Aucune image ajoutée à cette page.</p>
                            <template x-for="(image, i) in images" :key="image.uuid">
                                <div class="flex min-w-0 items-center gap-3 rounded-[10px] border border-[#c6c6ce] bg-[#e7eff1] p-3 dark:border-[#303030] dark:bg-[#1f1f1f]">
                                    <img :src="image.url" alt="" class="size-12 shrink-0 rounded-md object-cover">
                                    @if ($canMedia)<input type="hidden" name="images[]" :value="image.uuid">@endif
                                    <div class="min-w-0 flex-1"><p class="truncate text-sm font-medium" x-text="image.name"></p><p class="text-xs text-[#45464e] dark:text-[#bcbcbc]" x-text="(i === 0 ? 'Image principale' : 'Image ' + (i + 1)) + (image.width && image.height ? ' · ' + image.width + ' × ' + image.height : '')"></p></div>
                                    @if ($canMedia)
                                        <div class="flex shrink-0 items-center gap-1">
                                            <button type="button" title="Monter" aria-label="Monter l’image" x-bind:disabled="busy || i === 0" x-on:click="moveImage(i, -1)" class="rounded p-1 hover:bg-white disabled:opacity-30 dark:hover:bg-[#303030]"><flux:icon.chevron-up class="size-4" /></button>
                                            <button type="button" title="Descendre" aria-label="Descendre l’image" x-bind:disabled="busy || i === images.length - 1" x-on:click="moveImage(i, 1)" class="rounded p-1 hover:bg-white disabled:opacity-30 dark:hover:bg-[#303030]"><flux:icon.chevron-down class="size-4" /></button>
                                            <button type="button" title="Retirer" aria-label="Retirer l’image" x-bind:disabled="busy" x-on:click="images.splice(i, 1); sync()" class="rounded p-1 hover:bg-red-100 hover:text-red-700 dark:hover:bg-red-950"><flux:icon.trash class="size-4" /></button>
                                        </div>
                                    @endif
                                </div>
                            </template>
                            @if ($canMedia)
                                <template x-for="(file, i) in files" :key="file.url">
                                    <div class="flex min-w-0 items-center gap-3 rounded-[10px] border border-[#c6c6ce] bg-[#e7eff1] p-3 dark:border-[#303030] dark:bg-[#1f1f1f]"><img :src="file.url" alt="" class="size-12 shrink-0 rounded-md object-cover"><div class="min-w-0 flex-1"><p x-text="file.name" class="truncate text-sm font-medium"></p><p class="text-xs text-[#45464e] dark:text-[#bcbcbc]">Nouvelle image · non publiée</p></div><button type="button" aria-label="Retirer la nouvelle image" x-bind:disabled="busy" x-on:click="removeFile(i)" class="rounded p-1 hover:text-red-700"><flux:icon.trash class="size-4" /></button></div>
                                </template>
                                <input x-ref="upload" type="file" multiple accept="image/jpeg,image/png,image/webp" x-on:change="addFiles($event)" hidden>
                                <button type="button" x-bind:disabled="busy" x-on:click="$refs.upload.click()" class="flex w-full items-center justify-center gap-2 rounded-md border border-dashed border-[#76777e] px-3 py-3 text-sm font-medium hover:bg-[#e7eff1] disabled:opacity-40 dark:hover:bg-[#1f1f1f]"><flux:icon.photo class="size-5" /> Ajouter une image</button>
                                <p class="text-xs leading-relaxed text-[#45464e] dark:text-[#bcbcbc]">JPG, PNG ou WebP. 5 Mo et 5 000 pixels maximum par image. Pour remplacer une image, retirez-la puis ajoutez la nouvelle.</p>
                            @endif
                        @else<p class="text-sm text-[#45464e] dark:text-[#bcbcbc]">Vous ne disposez pas des droits de consultation des images.</p>@endif
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[#c6c6ce] pt-4 dark:border-[#303030]">
                    @if ($canContent || $canMedia)<button type="button" x-cloak x-show="localDirty" x-bind:disabled="busy" x-on:click="cancel()" class="text-sm font-medium hover:underline">Annuler</button>@endif
                    @if ($canMedia && ($selectedCategory || $canContent))<button type="button" x-bind:disabled="busy" x-on:click="reset()" class="rounded-md px-2 py-1.5 text-sm font-medium text-[#ba1a1a] hover:bg-red-50 dark:text-[#ffb4ab] dark:hover:bg-red-950">Réinitialiser la page</button>@endif
                </div>
            </section>
            <section aria-label="Aperçu de la boutique" class="flex min-w-0 flex-col gap-4 bg-[#e7eff1] p-4 sm:p-6 dark:bg-[#171717]">
                @if ($canPreview)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-xs font-medium text-[#45464e] dark:text-[#bcbcbc]">Aperçu en direct · Template {{ $previewTemplateName }}</p>
                        <div class="flex flex-wrap items-center gap-1 rounded-md border border-[#c6c6ce] bg-white p-1 dark:border-[#303030] dark:bg-[#101010]" role="group" aria-label="Taille de l’aperçu">
                            @foreach (['desktop' => 'Ordinateur', 'tablet' => 'Tablette', 'mobile' => 'Mobile'] as $mode => $label)
                                <button type="button" x-on:click="viewport = @js($mode)" x-bind:aria-pressed="viewport === @js($mode)" x-bind:class="viewport === @js($mode) ? 'bg-black text-white dark:bg-[#ffffff] dark:text-[#000000]' : 'text-[#45464e] hover:bg-[#e7eff1] dark:text-[#bcbcbc] dark:hover:bg-[#1f1f1f]'" class="inline-flex items-center gap-1.5 rounded px-2 py-1.5 text-xs font-medium">@if ($mode === 'desktop')<flux:icon.computer-desktop class="size-4" />@elseif ($mode === 'tablet')<flux:icon.device-tablet class="size-4" />@else<flux:icon.device-phone-mobile class="size-4" />@endif{{ $label }}</button>
                            @endforeach
                            <button type="button" x-on:click="fullScreen()" class="inline-flex items-center gap-1.5 rounded px-2 py-1.5 text-xs font-medium text-[#45464e] hover:bg-[#e7eff1] dark:text-[#bcbcbc] dark:hover:bg-[#1f1f1f]"><flux:icon.arrows-pointing-out class="size-4" />Plein écran</button>
                        </div>
                    </div>
                    <div x-ref="previewShell" x-bind:class="viewport === 'mobile' ? 'max-w-[390px]' : (viewport === 'tablet' ? 'max-w-[768px]' : 'max-w-full')" class="aydra-preview-shell mx-auto flex w-full min-w-0 flex-col overflow-hidden rounded-[10px] border border-[#c6c6ce] bg-white shadow-sm [&:fullscreen]:max-w-none [&:fullscreen]:rounded-none dark:border-[#303030] dark:bg-[#101010]">
                        <div class="flex min-w-0 items-center justify-between gap-3 border-b border-[#c6c6ce] bg-[#e7eff1] px-4 py-2.5 dark:border-[#303030] dark:bg-[#1f1f1f]">
                            <div aria-hidden="true" class="flex shrink-0 gap-1.5"><span class="size-2.5 rounded-full bg-[#c6c6ce]"></span><span class="size-2.5 rounded-full bg-[#c6c6ce]"></span><span class="size-2.5 rounded-full bg-[#c6c6ce]"></span></div>
                            <span class="truncate font-mono text-xs text-[#45464e] dark:text-[#bcbcbc]" title="{{ request()->getHttpHost() }}{{ $publishedUrl }}">{{ request()->getHttpHost() }}{{ $publishedUrl }}</span><span class="w-10 shrink-0"></span>
                        </div>
                        <iframe x-ref="frame" x-on:load="frameLoaded()" title="Aperçu privé du brouillon" sandbox="allow-same-origin" src="{{ $previewUrl }}" class="h-[70vh] min-h-[420px] w-full flex-1 border-0 bg-white" style="flex-basis: 70vh"></iframe>
                    </div>
                    <p class="text-xs text-[#45464e] dark:text-[#bcbcbc]">L’aperçu utilise la vitrine réelle de {{ $shop->shop_name }}. Les modifications locales ne sont visibles publiquement qu’après publication.</p>
                @else
                    <div class="rounded-md border border-[#c6c6ce] bg-white p-6 text-sm dark:border-[#303030] dark:bg-[#101010]">Vous ne disposez pas du droit de prévisualisation.</div>
                @endif
            </section>
        </div>
    </form>
</div>
