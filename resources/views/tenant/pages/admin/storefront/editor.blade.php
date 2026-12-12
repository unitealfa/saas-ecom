@php
    $canContent = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.content.update');
    $canMedia = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.media.update');
    $canPreview = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview');
    $canPublish = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
    $canDiscard = $canContent && $canMedia
        && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update')
        && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.header.update')
        && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.footer.update');
    $initialTitle = $selectedCategory?->name ?? $selectedPage?->title ?? '';
    $initialBody = $selectedCategory ? ($selectedCategory->description ?? '') : ($selectedPage?->body ?? '');
    $inputTitle = old('title', $initialTitle);
    $inputBody = old('body', $initialBody);
    $defaultTitle = $selectedCategory?->name ?? ('Bienvenue dans '.$shop->shop_name);
    $defaultBody = $selectedCategory?->description ?? ($selectedCategory ? '' : ($shop->description ?? ''));
    $previewUrl = route('tenant.admin.storefront.preview', $selectedCategory ? ['category' => $selectedCategory->uuid] : [], absolute: false);
    $publishedUrl = $selectedCategory ? route('tenant.storefront.category', $selectedCategory->slug, absolute: false) : route('tenant.home', absolute: false);
@endphp
<div class="space-y-5" x-data="{
    title: @js($inputTitle), body: @js($inputBody), initialTitle: @js($initialTitle), initialBody: @js($initialBody),
    defaultTitle: @js($defaultTitle), defaultBody: @js($defaultBody), selected: @js($selection), mobile: false, fileDirty: false, orderDirty: false, submitting: false, previewUrls: [],
    get dirty() { return this.title !== this.initialTitle || this.body !== this.initialBody || this.fileDirty || this.orderDirty },
    resetLocal() { this.title = this.initialTitle; this.body = this.initialBody; this.$el.querySelectorAll('input[type=file]').forEach(input => { input.value = ''; input.dispatchEvent(new Event('change', { bubbles: true })); }); this.fileDirty = false; if (this.$refs.orderList) [...this.$refs.orderList.children].sort((a, b) => Number(a.dataset.original) - Number(b.dataset.original)).forEach(node => this.$refs.orderList.append(node)); this.orderDirty = false; this.sync(); },
    guardSubmit(event) { const form = event.target; const textDirty = this.title !== this.initialTitle || this.body !== this.initialBody; const otherFiles = [...this.$el.querySelectorAll('input[type=file]')].some(input => input.files.length && !form.contains(input)); const otherOrder = this.orderDirty && (!this.$refs.orderList || !form.contains(this.$refs.orderList)); if ((textDirty && !form.matches('[data-content-form]') || otherFiles || otherOrder) && !confirm('Cette action abandonnera les autres modifications non enregistrées. Continuer ?')) { event.preventDefault(); event.stopPropagation(); return; } queueMicrotask(() => { if (!event.defaultPrevented) this.submitting = true; }); },
    sync() { try { const d = this.$refs.frame?.contentDocument; if (!d) return; const t = d.querySelector('[data-storefront-preview-title]'); const b = d.querySelector('[data-storefront-preview-body]'); if (t) t.textContent = this.title || this.defaultTitle; if (b) { b.textContent = this.body || this.defaultBody; b.hidden = !b.textContent; } } catch (_) {} },
    syncImages() { try { const d = this.$refs.frame?.contentDocument; const box = d?.querySelector('[data-storefront-preview-images]'); if (!box) return; box.querySelectorAll('[data-local-image]').forEach(image => image.remove()); box.querySelectorAll('[data-storefront-image]').forEach(image => image.hidden = false); this.previewUrls.forEach(url => URL.revokeObjectURL(url)); this.previewUrls = []; this.$el.querySelectorAll('input[type=file]').forEach(input => { const file = input.files[0]; if (!file || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) return; const old = [...box.querySelectorAll('[data-storefront-image]')].find(image => image.dataset.storefrontImage === input.dataset.replaceId); const image = d.createElement('img'); const url = URL.createObjectURL(file); this.previewUrls.push(url); image.src = url; image.alt = 'Aperçu local non enregistré'; image.className = old?.className || 'h-auto w-full rounded-lg object-cover'; image.dataset.localImage = 'true'; if (old) { old.hidden = true; old.after(image); } else box.append(image); }); } catch (_) {} },
    changePage(event) { const next = event.target.value; if (this.dirty && !confirm('Abandonner les modifications non enregistrées ?')) { event.target.value = this.selected; return; } this.initialTitle = this.title; this.initialBody = this.body; this.fileDirty = false; this.orderDirty = false; const u = new URL(@js(route('tenant.admin.storefront.index', absolute: false)), window.location.origin); if (next !== 'home') u.searchParams.set('category', next); window.location.assign(u); },
    frameLoaded() { this.sync(); this.syncImages(); try { const d = this.$refs.frame.contentDocument; d.addEventListener('click', e => { const a = e.target.closest('a'); if (!a) return; const u = new URL(a.href, window.location.origin); const preview = new URL(@js(route('tenant.admin.storefront.preview', absolute: false)), window.location.origin); if (u.origin !== preview.origin || u.pathname !== preview.pathname) { e.preventDefault(); return; } const next = u.searchParams.get('category') || 'home'; if (next === this.selected) return; e.preventDefault(); if (this.dirty && !confirm('Abandonner les modifications non enregistrées ?')) return; this.initialTitle = this.title; this.initialBody = this.body; this.fileDirty = false; this.orderDirty = false; const target = new URL(@js(route('tenant.admin.storefront.index', absolute: false)), window.location.origin); if (next !== 'home') target.searchParams.set('category', next); window.location.assign(target); }); } catch (_) {} }
}" x-on:beforeunload.window="if (dirty && !submitting) { $event.preventDefault(); $event.returnValue = ''; }" x-on:submit.capture="guardSubmit($event)"
   x-on:change.capture="if ($event.target.type === 'file') { fileDirty = [...$el.querySelectorAll('input[type=file]')].some(input => input.files.length > 0); syncImages(); }">
    <div class="flex flex-wrap items-end gap-3">
        <label class="block flex-1">Page
            <select class="block w-full rounded border p-2" x-on:change="changePage($event)">
                <option value="home" @selected($selection === 'home')>Accueil</option>
                @foreach ($categories as $category)
                    @if ($category->is_active)<option value="{{ $category->uuid }}" @selected($selection === $category->uuid)>{{ $category->name }}</option>@endif
                @endforeach
            </select>
        </label>
        <span class="text-sm">Brouillon</span><span class="text-sm text-amber-600" x-show="dirty">Modifications non enregistrées</span>
        <a class="underline" href="{{ $publishedUrl }}" target="_blank" rel="noopener noreferrer">Voir la version publiée</a>
    </div>
    <div class="grid gap-5 lg:grid-cols-[minmax(16rem,22rem)_minmax(0,1fr)]">
        <aside class="space-y-5 rounded border p-4">
            <flux:heading>Contenu</flux:heading>
            @if ($canContent)
                <form data-content-form method="POST" action="{{ route('tenant.admin.storefront.content.update', absolute: false) }}" class="space-y-3">
                    @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}">
                    @if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                    @if ($selectedCategory)
                        <p>Nom : {{ $selectedCategory->name }}</p><p>Description : {{ $selectedCategory->description }}</p>
                    @else
                        <label class="block">Titre <input class="block w-full rounded border p-2" name="title" maxlength="255" x-model="title" x-on:input="sync()"></label>
                        <label class="block">Texte secondaire <textarea class="block w-full rounded border p-2" name="body" maxlength="10000" x-model="body" x-on:input="sync()"></textarea></label>
                        <flux:button type="submit">Enregistrer le brouillon</flux:button>
                    @endif
                </form>
            @endif
            @if ($canMedia)
                <flux:heading>Images</flux:heading>
                @if ($selectedPage)
                    @foreach ($images as $image)
                        <div class="space-y-2 rounded border p-2">
                            <img class="h-24 max-w-full object-contain" src="{{ route('tenant.admin.storefront.preview-image', ['page' => $selectedPage->uuid, 'media' => $image['uuid']], absolute: false) }}" alt="Image du brouillon">
                            <form x-data="{ localUrl: null }" method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.storefront.images.replace', ['page' => $selectedPage->uuid, 'media' => $image['uuid']], absolute: false) }}">
                                @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                                <label>Remplacer <input required type="file" name="image" data-replace-id="{{ $image['uuid'] }}" accept="image/jpeg,image/png,image/webp" x-on:change="if (localUrl) URL.revokeObjectURL(localUrl); localUrl = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : null"></label><img x-show="localUrl" x-bind:src="localUrl" alt="Aperçu local du remplacement" class="h-24 max-w-full object-contain"><flux:button type="submit">Remplacer</flux:button>
                            </form>
                            <form method="POST" action="{{ route('tenant.admin.storefront.images.remove', ['page' => $selectedPage->uuid, 'media' => $image['uuid']], absolute: false) }}">
                                @csrf @method('DELETE') <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                                <flux:button type="submit">Retirer</flux:button>
                            </form>
                        </div>
                    @endforeach
                    @if (count($images) > 1)
                        <form method="POST" action="{{ route('tenant.admin.storefront.images.reorder', ['page' => $selectedPage->uuid], absolute: false) }}" class="space-y-2">
                            @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                            <p>Ordre des images</p><div x-ref="orderList">
                                @foreach ($images as $image)<div class="flex gap-2" data-original="{{ $loop->index }}"><input type="hidden" name="images[]" value="{{ $image['uuid'] }}"><span>Image {{ $loop->iteration }}</span><button type="button" x-on:click="if ($el.parentElement.previousElementSibling) { $el.parentElement.previousElementSibling.before($el.parentElement); orderDirty = true }">Monter</button><button type="button" x-on:click="if ($el.parentElement.nextElementSibling) { $el.parentElement.nextElementSibling.after($el.parentElement); orderDirty = true }">Descendre</button></div>@endforeach
                            </div><flux:button type="submit">Enregistrer l’ordre</flux:button>
                        </form>
                    @endif
                    <form x-data="{ localUrl: null }" method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.storefront.images.add', ['page' => $selectedPage->uuid], absolute: false) }}" class="space-y-2">
                        @csrf <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                        <label>Ajouter une image <input required type="file" name="image" accept="image/jpeg,image/png,image/webp" x-on:change="if (localUrl) URL.revokeObjectURL(localUrl); localUrl = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : null"></label><img x-show="localUrl" x-bind:src="localUrl" alt="Aperçu local de l’image" class="h-24 max-w-full object-contain"><flux:button type="submit">Ajouter</flux:button>
                    </form>
                @else
                    <form method="POST" action="{{ route('tenant.admin.storefront.images.prepare', absolute: false) }}">
                        @csrf <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                        <flux:button type="submit">Préparer les images</flux:button>
                    </form>
                @endif
            @endif
            @if ($canContent || $canMedia)<flux:button type="button" x-show="dirty" x-on:click="resetLocal()">Annuler les modifications locales</flux:button>@endif
            @if ($canMedia && ($selectedCategory || $canContent))
                <form method="POST" action="{{ route('tenant.admin.storefront.reset', absolute: false) }}" x-on:submit="if (!confirm('Réinitialiser le contenu et les images de cette page ?')) $event.preventDefault()">
                    @csrf <input type="hidden" name="version" value="{{ $draft->version }}">@if ($selectedCategory)<input type="hidden" name="category" value="{{ $selectedCategory->uuid }}">@endif
                    <flux:button type="submit">Réinitialiser la page</flux:button>
                </form>
            @endif
        </aside>
        <section class="min-w-0 space-y-3" aria-label="Aperçu de la boutique">
            @if ($canPreview)
                <div class="flex flex-wrap gap-2"><flux:button type="button" x-on:click="mobile = false">Ordinateur</flux:button><flux:button type="button" x-on:click="mobile = true">Mobile</flux:button><flux:button type="button" x-on:click="$refs.frame.requestFullscreen()">Plein écran</flux:button></div>
                <iframe x-ref="frame" x-on:load="frameLoaded()" title="Aperçu privé du brouillon" sandbox="allow-same-origin" src="{{ $previewUrl }}" class="mx-auto h-[70vh] w-full rounded border bg-white" x-bind:class="mobile ? 'max-w-sm' : 'max-w-full'"></iframe>
            @else
                <p>Vous ne disposez pas du droit de prévisualisation.</p>
            @endif
        </section>
    </div>
    <p class="text-sm">La publication concerne tout le brouillon Apparence, y compris les modifications des autres pages et templates.</p>
    <div class="flex flex-wrap gap-3">
        @if ($canPublish)<form method="POST" action="{{ route('tenant.admin.storefront.publish', absolute: false) }}" x-on:submit="if (!confirm('Publier tout le brouillon Apparence ?')) $event.preventDefault()">@csrf <input type="hidden" name="version" value="{{ $draft->version }}"><flux:button type="submit">Publier</flux:button></form>@endif
        @if ($canDiscard)<form method="POST" action="{{ route('tenant.admin.storefront.discard', absolute: false) }}" x-on:submit="if (!confirm('Abandonner tout le brouillon et restaurer la version publiée ?')) $event.preventDefault()">@csrf <input type="hidden" name="version" value="{{ $draft->version }}"><flux:button type="submit">Abandonner le brouillon</flux:button></form>@endif
    </div>
</div>
