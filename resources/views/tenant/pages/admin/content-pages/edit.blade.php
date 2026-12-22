@php
    $shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name;
@endphp
<x-tenant::layouts.app title="Modifier la Landing Page" :shop-name="$shopName">
    @if (session('status'))<div role="status" class="mb-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
    @if ($errors->any())<div role="alert" class="mb-4 rounded-lg border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
    @php
        $draft = is_array($page->content['draft'] ?? null) ? $page->content['draft'] : null;
        $formContent = \App\Services\Tenant\Storefront\LandingPageMarkup::editorContent($draft['content'] ?? $page->content);
    @endphp
    <section class="mx-auto grid max-w-[90rem] gap-6 min-w-0" x-data="{ copied:'', dirty:false, step:2, device:'desktop', uploading:false, uploadBlocked:false, uploadMessage:'', previewTimer:null,
        async uploadImages(form) {
            if (this.uploading || this.uploadBlocked) return;
            this.uploading=true; this.uploadMessage='';
            let committed=false;
            try {
                const response=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{Accept:'application/json'},credentials:'same-origin',redirect:'error'});
                if (!response.ok) { const error=await response.json().catch(()=>({})); throw new Error(error.message || 'Importation refusée.'); }
                committed=true;
                const result=await response.json();
                const refreshed=await fetch(window.location.href,{credentials:'same-origin',cache:'no-store',redirect:'error'});
                if (!refreshed.ok) throw new Error('Actualisation impossible.');
                const doc=new DOMParser().parseFromString(await refreshed.text(),'text/html');
                const library=doc.querySelector('#landing-image-library');
                const version=library?.querySelector('[name=expected_version]')?.value;
                if (!library || Number(version)!==result.version) throw new Error('Version modifiée dans une autre session.');
                const prompt=doc.querySelector('[x-ref=aydraAiPrompt]');
                if (this.$refs.aydraAiPrompt &amp;&amp; !prompt) throw new Error('Prompt indisponible.');
                if (prompt &amp;&amp; this.$refs.aydraAiPrompt) this.$refs.aydraAiPrompt.value=prompt.value;
                document.querySelector('#landing-image-library').replaceWith(library);
                for (const input of this.$el.querySelectorAll('[name=expected_version]')) input.value=version;
                this.uploadMessage='Images importées.';
                this.schedulePreview();
            } catch(error) {
                this.uploadMessage=error.message;
                if (committed) { this.uploadBlocked=true; this.uploadMessage+=' Copiez votre HTML/CSS avant de recharger la page.'; }
            } finally { this.uploading=false; }
        },
        schedulePreview() {
            clearTimeout(this.previewTimer);
            this.previewTimer=setTimeout(()=>this.refreshPreview(),900);
        },
        refreshPreview() {
            const editor=document.getElementById('landing-editor-form');
            const frame=document.getElementById('landing-live-preview');
            if (!editor || !frame || this.uploading || this.uploadBlocked) return;
            const form=document.createElement('form'); form.method='POST'; form.action=frame.dataset.liveUrl; form.target=frame.name;
            for (const [name,value] of new FormData(editor)) { if(name==='_method') continue; const input=document.createElement('input'); input.type='hidden'; input.name=name; input.value=value; form.append(input); }
            document.body.append(form); form.submit(); form.remove();
        }, async copyText(text){ try { if(!navigator.clipboard) throw new Error(); await navigator.clipboard.writeText(text); this.copied='Copié dans le presse-papiers.'; } catch { window.prompt('Copiez le texte',text); } } }" x-on:landing-upload="uploadImages($event.detail.form)" x-on:submit.capture="if (uploading || uploadBlocked) { $event.preventDefault(); return; } if (dirty &amp;&amp; $event.target.id !== 'landing-editor-form') { $event.preventDefault(); alert('Enregistrez votre brouillon avant cette action pour conserver votre contenu.'); }" x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }" >
        <p class="sr-only" role="status" aria-live="polite" x-text="copied"></p>
        <div><flux:button variant="ghost" icon="arrow-left" :href="route('tenant.admin.content-pages.index', absolute: false)">Pages de contenu</flux:button></div>
        <header class="flex flex-wrap items-end justify-between gap-4"><div><flux:heading size="xl">{{ $draft['title'] ?? $page->title }}</flux:heading><flux:text class="mt-1">Produit lié : {{ $page->product?->name }} · Version {{ $page->version }} · {{ $draft !== null ? 'Modifications en brouillon' : ($page->is_published ? 'Publiée' : 'Brouillon') }}</flux:text></div>
            <div x-show="step===2" class="flex flex-wrap gap-2">@if (!$page->trashed() && $canManage)<button type="submit" form="landing-editor-form" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm font-medium dark:border-zinc-600">Enregistrer le brouillon</button>@endif @if ($canPreview && !$page->trashed())<flux:button :href="route('tenant.admin.content-pages.preview', $page->uuid, absolute: false)" target="_blank">Prévisualiser</flux:button>@endif @if ($page->is_published && !$page->trashed())<a class="rounded-lg border px-3 py-2 text-sm" href="{{ route('tenant.storefront.landing', $page->slug, absolute: false) }}" target="_blank">Voir la page</a>@endif</div>
        </header>
        @if ($page->trashed())
            <div class="rounded-xl border border-amber-400 bg-amber-50 p-4 text-sm dark:bg-amber-950">Page archivée, inaccessible au public. Le contenu et les médias sont conservés.@if ($canManage)<form method="post" action="{{ route('tenant.admin.content-pages.restore', $page->uuid, absolute: false) }}" class="mt-3">@csrf<input type="hidden" name="expected_version" value="{{ $page->version }}"><flux:button type="submit">Restaurer en brouillon</flux:button></form>@endif</div>
        @else
            <section class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:grid-cols-3 dark:border-zinc-700"><p>Quota pages : {{ $quota['pages'] }} / {{ $quota['page_limit'] ?? 'illimité' }}</p><p>Adresses : {{ 1 + $page->additionalUrls()->count() }} / {{ $quota['urls_per_page'] ?? 'illimité' }}</p><p>Pages de ce produit : {{ $productPageCount }} / {{ $quota['pages_per_product'] ?? 'illimité' }}</p></section>
            @unless ($withinQuota)<p role="status" class="rounded-lg border border-amber-300 p-3 text-sm">Cette page dépasse le quota de votre offre. Elle est inaccessible au public tant que le quota est dépassé ; son contenu est conservé.</p>@endunless
            <div x-show="step===2" class="grid gap-4">
            @if ($canManageMedia)
                @include('tenant.pages.admin.content-pages.image-library')
            @elseif ($canManage)
                <p class="rounded-xl border p-4 text-sm">Les visuels de cette page sont indépendants de la fiche produit. Votre rôle ne permet pas de gérer sa bibliothèque d’images.</p>
            @endif
            </div>
            @if ($canManage)
                <form id="landing-editor-form" x-on:input="dirty=true; schedulePreview()" x-on:invalid.capture="step = ['title','slug','meta_title','meta_description'].includes($event.target.name) ? 1 : 2" x-on:submit="dirty=false" method="post" action="{{ route('tenant.admin.content-pages.update', $page->uuid, absolute: false) }}" class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:p-6 dark:border-zinc-700">
                    @csrf @method('put')<input type="hidden" name="expected_version" value="{{ $page->version }}">
                    <div class="flex flex-wrap items-center gap-3 text-sm font-semibold"><span x-text="step===1 ? 'Étape 1 sur 2 — Informations générales' : 'Étape 2 sur 2 — Conception'"></span><button type="button" x-show="step===2" x-on:click="step=1" class="underline">Retour aux informations générales</button></div>
                    <div x-show="step===1" class="grid gap-4">
                    <p>Produit associé : {{ $page->product?->name }}</p>
                    <div class="grid gap-4 sm:grid-cols-2"><label class="grid gap-1 text-sm font-medium">Titre<input name="title" required maxlength="255" value="{{ old('title', $draft['title'] ?? $page->title) }}" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label><label class="grid gap-1 text-sm font-medium">Adresse principale<input name="slug" required pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="255" value="{{ old('slug', $draft['slug'] ?? $page->slug) }}" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label><label class="grid gap-1 text-sm font-medium">Titre SEO<input name="meta_title" maxlength="255" value="{{ old('meta_title', $draft['meta_title'] ?? $page->meta_title) }}" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label><label class="grid gap-1 text-sm font-medium">Description SEO<input name="meta_description" maxlength="1000" value="{{ old('meta_description', $draft['meta_description'] ?? $page->meta_description) }}" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label></div>
                    <button type="button" class="w-fit rounded-lg border px-4 py-2" x-on:click="if (Array.from($el.closest('form').querySelectorAll('[name=title],[name=slug],[name=meta_title],[name=meta_description]')).every(field => field.reportValidity())) step=2">Suivant</button>
                    </div>
                    <div x-show="step===2" class="grid gap-4">
                    <h2 class="text-lg font-semibold">Concevoir votre Landing Page</h2>
                    <label class="grid gap-2 text-sm font-semibold">Modèle de départ (facultatif)
                    <select name="content[template]" x-on:change="if (confirm('Remplacer le HTML et le CSS actuels par ce modèle ?')) { const option=$el.selectedOptions[0]; $el.form.elements['content[html]'].value=option.dataset.html; $el.form.elements['content[css]'].value=option.dataset.css; $el.dataset.previous=$el.value; dirty=true; schedulePreview(); } else { $el.value=$el.dataset.previous; }" data-previous="{{ old('content.template', $formContent['template'] ?? 'blank') }}" class="rounded-lg border p-2 dark:bg-zinc-900">
                    @foreach ($templates as $key => $item)
                    <option value="{{ $key }}" data-html="{{ $item['html'] }}" data-css="{{ $item['css'] }}" @selected(old('content.template', $formContent['template'] ?? 'blank') === $key)>{{ $item['name'] }}</option>
                    @endforeach
                    </select></label>
                    <div class="grid gap-2 rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60"><div class="flex flex-wrap items-center justify-between gap-2"><div><h3 class="font-semibold">Créer le design avec une IA</h3><p class="text-sm text-zinc-600 dark:text-zinc-300">Le prompt inclut les données commerciales du produit et les références anonymisées. Vérifiez les données avant de les partager avec une IA externe.</p></div><flux:button type="button" x-on:click="copyText($refs.aydraAiPrompt.value)">Copier le prompt IA</flux:button></div><p x-show="copied" class="text-sm text-emerald-700 dark:text-emerald-300" x-text="copied"></p>
                    @include('tenant.pages.admin.content-pages.ai-guide')
                    </div>
                    <div class="grid gap-2 rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700"><p class="font-semibold">Formulaire officiel AYDRA</p><code class="break-all">&lt;div data-aydra-product-form&gt;&lt;/div&gt;</code><p>Insérez ce conteneur une seule fois entre deux blocs HTML. Placez les emplacements officiels à l’intérieur pour personnaliser le formulaire, ou laissez-le vide pour le formulaire standard. Pour guider vers le formulaire, utilisez au maximum un lien d’appel à l’action, par exemple <code>&lt;a href="#aydra-order-form" class="lp-buy"&gt;Choisir mes options&lt;/a&gt;</code>. Le bouton final est fourni dans le formulaire.</p><button type="button" x-on:click="copyText('<div data-aydra-product-form></div>')" class="w-fit underline">Copier le snippet</button></div>
                    <div class="grid min-w-0 gap-4 lg:grid-cols-2"><label class="grid min-w-0 gap-2 text-sm font-semibold">HTML — page et formulaire<textarea name="content[html]" rows="20" spellcheck="false" required class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 font-mono text-sm dark:border-zinc-700">{{ old('content.html', $formContent['html'] ?? '') }}</textarea></label>
                    <label class="grid min-w-0 gap-2 text-sm font-semibold">CSS — page et formulaire<textarea name="content[css]" rows="20" spellcheck="false" class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 font-mono text-sm dark:border-zinc-700">{{ old('content.css', $formContent['css'] ?? '') }}</textarea><span class="font-normal text-zinc-600 dark:text-zinc-300">Classes .lp-* uniquement. Flex, grid et &#64;media de largeur sont autorisés. Le CSS s’applique aussi au formulaire personnalisé. Les emplacements obligatoires doivent rester visibles.</span></label></div>
                    <input type="hidden" name="content[form_html]" value="">
                    <input type="hidden" name="content[form_css]" value="">
                    @error('content.form_html')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('content.form_css')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <section class="grid gap-2 rounded-xl border p-4 text-sm"><h3 class="font-semibold">Visibilité sur Google</h3><input type="hidden" name="indexable" value="0"><label class="flex items-start gap-2"><input type="checkbox" name="indexable" value="1" @checked(old('indexable', $draft['indexable'] ?? $page->indexable))>Autoriser ma page à apparaître dans les résultats de recherche Google.</label><p>Activez cette option pour permettre aux internautes de découvrir votre page sur Google ou d’autres moteurs de recherche. Cela ne garantit pas son apparition.</p><p>Laissez cette option décochée pour partager votre page publiée via son lien direct, par exemple sur Facebook, Instagram ou WhatsApp.</p></section>
                    </div>
                    @foreach (['html', 'css', 'slug', 'title', 'expected_version', 'content'] as $errorKey) @error($errorKey)<p class="text-sm text-red-600">{{ $message }}</p>@enderror @endforeach
                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700"><span class="text-sm text-zinc-600 dark:text-zinc-300" x-text="dirty ? 'Modifications non enregistrées' : 'Aperçu basé sur le dernier brouillon enregistré.'"></span><span class="text-sm text-emerald-700 dark:text-emerald-300" aria-live="polite" x-text="copied"></span><flux:button type="submit" variant="primary">Enregistrer le brouillon</flux:button></div>
                </form>
                <section x-show="step===2" class="grid gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700"><h2 class="font-semibold">Adresses publiques</h2><p><a class="underline" href="{{ route('tenant.storefront.landing', $page->slug, absolute: false) }}" target="_blank">{{ route('tenant.storefront.landing', $page->slug, absolute: false) }}</a> (principale) <button type="button" x-on:click="copyText(@js(route('tenant.storefront.landing', $page->slug)))" class="ml-2 text-sm underline">Copier</button></p>@foreach ($page->additionalUrls as $url)<div class="flex flex-wrap items-center justify-between gap-2"><a class="underline" href="{{ route('tenant.storefront.landing', $url->slug, absolute: false) }}" target="_blank">{{ route('tenant.storefront.landing', $url->slug, absolute: false) }}</a><button type="button" x-on:click="copyText(@js(route('tenant.storefront.landing', $url->slug)))" class="text-sm underline">Copier</button><form method="post" action="{{ route('tenant.admin.content-pages.urls.destroy', [$page->uuid, $url->uuid], absolute: false) }}">@csrf @method('delete')<input type="hidden" name="expected_version" value="{{ $page->version }}"><flux:button type="submit" variant="danger">Retirer ce lien</flux:button></form></div>@endforeach
                    <form method="post" action="{{ route('tenant.admin.content-pages.urls.store', $page->uuid, absolute: false) }}" class="grid gap-2 sm:grid-cols-[1fr_auto]">@csrf<input type="hidden" name="expected_version" value="{{ $page->version }}"><label class="grid gap-1 text-sm">Nouvelle adresse<input name="slug" required pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="255" placeholder="ex. collection-ete" class="rounded-lg border border-zinc-300 bg-white px-3 py-2 text-zinc-900 dark:bg-zinc-900 dark:text-zinc-100 dark:border-zinc-700"></label><flux:button type="submit" class="self-end">Ajouter l’adresse</flux:button>@error('quota')<p class="text-sm text-red-600 sm:col-span-2">{{ $message }}</p>@enderror</form>
                </section>
            @endif
            @if ($canPreview)<section x-show="step===2" class="grid gap-3 rounded-xl border border-zinc-200 p-4 sm:p-6 dark:border-zinc-700"><div class="flex flex-wrap justify-between gap-2"><div><h2 class="text-lg font-semibold">Aperçu</h2><p class="text-sm text-zinc-600 dark:text-zinc-300">Aperçu actualisé après la saisie, sans publication ni enregistrement.</p></div><div class="flex gap-2"><flux:button type="button" size="sm" x-bind:aria-pressed="device==='desktop'" x-on:click="device='desktop'">Ordinateur</flux:button><flux:button type="button" size="sm" x-bind:aria-pressed="device==='tablet'" x-on:click="device='tablet'">Tablette</flux:button><flux:button type="button" size="sm" x-bind:aria-pressed="device==='mobile'" x-on:click="device='mobile'">Mobile</flux:button></div></div><iframe id="landing-live-preview" name="landing-live-preview" data-live-url="{{ route('tenant.admin.content-pages.preview.live', $page->uuid, absolute: false) }}" title="Aperçu de la Landing Page" src="{{ route('tenant.admin.content-pages.preview', $page->uuid, absolute: false) }}" x-bind:class="device==='mobile'?'mx-auto h-[720px] w-[390px] max-w-full':device==='tablet'?'mx-auto h-[900px] w-[768px] max-w-full':'h-[720px] w-full'" class="rounded-lg border bg-white"></iframe></section>@endif
            @if ($canManage || $canPublish)
                <div x-show="step===2" class="grid gap-4 rounded-xl border border-zinc-200 p-4 sm:p-6 dark:border-zinc-700"><div><h2 class="text-lg font-semibold">Publication</h2><p class="text-sm text-zinc-600 dark:text-zinc-300">Enregistrez vos modifications avant de les publier. Archiver la page la rend inaccessible sans effacer son contenu.</p></div><div class="flex flex-wrap gap-3">
                    @if ($canPublish && $page->is_published && $draft !== null)
                        <form method="post" action="{{ route('tenant.admin.content-pages.publication', $page->uuid, absolute: false) }}">@csrf @method('patch')<input type="hidden" name="expected_version" value="{{ $page->version }}"><input type="hidden" name="action" value="publish"><flux:button type="submit" variant="primary">Publier les modifications</flux:button></form>
                        <form method="post" action="{{ route('tenant.admin.content-pages.publication', $page->uuid, absolute: false) }}">@csrf @method('patch')<input type="hidden" name="expected_version" value="{{ $page->version }}"><input type="hidden" name="action" value="unpublish"><flux:button type="submit">Retirer de la publication</flux:button></form>
                    @elseif ($canPublish)
                        <form method="post" action="{{ route('tenant.admin.content-pages.publication', $page->uuid, absolute: false) }}">@csrf @method('patch')<input type="hidden" name="expected_version" value="{{ $page->version }}"><input type="hidden" name="action" value="{{ $page->is_published ? 'unpublish' : 'publish' }}"><flux:button type="submit" variant="primary">{{ $page->is_published ? 'Retirer de la publication' : 'Publier' }}</flux:button></form>
                    @endif
                    @if ($canManage)<form method="post" action="{{ route('tenant.admin.content-pages.archive', $page->uuid, absolute: false) }}" onsubmit="return confirm('Archiver cette page ? Son contenu sera conservé et son URL deviendra inaccessible.');">@csrf @method('delete')<input type="hidden" name="expected_version" value="{{ $page->version }}"><flux:button type="submit" variant="danger">Archiver la page</flux:button></form>@endif
                </div></div>
            @endif

        @endif
    </section>
</x-tenant::layouts.app>
