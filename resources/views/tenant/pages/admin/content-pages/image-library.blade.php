@php
    $imageUrls = $media->map(fn ($image) => route('tenant.storefront.landing.image', [$page->uuid, $image->uuid], absolute: false))->values()->all();
    $imageIds = $media->pluck('uuid')->values()->all();
@endphp
<section id="landing-image-library" aria-labelledby="landing-images-title" class="grid min-w-0 gap-5 rounded-xl border border-zinc-200 bg-white p-4 sm:p-6 dark:border-zinc-700 dark:bg-zinc-900"
    x-data="{ selectedImages: [], ids: @js($imageIds), files: [], drag: false,
        readFiles(input) { this.files = Array.from(input.files || []); this.$nextTick(() => { if (this.validBatch) this.$dispatch('landing-upload', { form: input.form }); }); },
        dropFiles(event) { this.drag = false; if (uploading || uploadBlocked) return; const transfer = new DataTransfer(); const seen = new Set(); for (const file of [...this.files, ...event.dataTransfer.files]) { const key = file.name + ':' + file.size + ':' + file.lastModified; if (!seen.has(key)) { seen.add(key); transfer.items.add(file); } } this.$refs.imageInput.files = transfer.files; this.readFiles(this.$refs.imageInput); },
        get totalBytes() { return this.files.reduce((sum, file) => sum + file.size, 0); },
        get validBatch() { return this.files.length > 0 && this.files.length <= 10 && this.totalBytes <= 15 * 1024 * 1024 && this.files.every(file => file.size > 0 && file.size <= 10 * 1024 * 1024); }
    }">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="landing-images-title" class="text-lg font-semibold">Bibliothèque d’images</h2>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">Ces images appartiennent uniquement à cette Landing Page. La galerie de la fiche produit n’est pas utilisée.</p>
        </div>
        <span class="rounded-lg bg-zinc-100 px-3 py-1.5 text-sm font-medium dark:bg-zinc-800">{{ $media->count() }} image(s)</span>
    </div>
    <form method="post" enctype="multipart/form-data" action="{{ route('tenant.admin.content-pages.images.store', $page->uuid, absolute: false) }}" class="grid gap-3" x-on:submit.prevent>
        @csrf
        <input type="hidden" name="expected_version" value="{{ $page->version }}">
        <div class="grid gap-2 rounded-xl border-2 border-dashed border-zinc-300 p-5 text-center dark:border-zinc-600"
             x-bind:class="drag ? 'border-sky-500 bg-sky-50 dark:bg-sky-950' : ''"
             x-on:dragover.prevent="drag=true" x-on:dragleave.prevent="drag=false" x-on:drop.prevent="dropFiles($event)">
            <p class="font-semibold">Déposez vos images ici</p>
            <label for="landing-image-input" class="text-sm text-zinc-600 dark:text-zinc-300">ou sélectionnez plusieurs fichiers</label>
            <input id="landing-image-input" x-ref="imageInput" x-on:change="readFiles($el)" type="file" name="images[]" accept="image/jpeg,image/png,image/webp" multiple required x-bind:disabled="uploading || uploadBlocked" class="mx-auto w-full max-w-md text-sm">
            <p class="text-xs text-zinc-500 dark:text-zinc-400">JPG, PNG, WebP · 10 images par lot · 10 Mio/image · 15 Mio/lot · 5 000 px par côté maximum.</p>
        </div>
        <div x-show="files.length > 0" class="flex flex-wrap items-center justify-between gap-3 text-sm">
            <span x-text="files.length + ' fichier(s) — ' + (totalBytes / 1048576).toFixed(1) + ' Mio'"></span>
            <button type="button" class="underline" x-on:click="$refs.imageInput.value=''; files=[]">Vider la sélection</button>
        </div>
        <p x-show="files.length > 0 && !validBatch" class="text-sm text-red-600 dark:text-red-400" role="alert">Le lot dépasse les limites d’importation ou contient un fichier vide.</p>
        <p role="status" aria-live="polite" x-show="uploading || uploadMessage" x-text="uploading ? 'Importation en cours…' : uploadMessage"></p>
        @foreach ($errors->getMessages() as $key => $messages)
            @if ($key === 'image' || $key === 'images' || str_starts_with($key, 'images.'))
                @foreach ($messages as $message)<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@endforeach
            @endif
        @endforeach
    </form>
    @if ($media->isNotEmpty())
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <label class="flex items-center gap-2"><input type="checkbox" x-bind:checked="selectedImages.length === Math.min(ids.length,50)" x-on:change="selectedImages = $el.checked ? ids.slice(0,50) : []"> {{ $media->count() > 50 ? 'Sélectionner les 50 premières' : 'Tout sélectionner' }}</label>
                <span aria-live="polite" x-text="selectedImages.length + ' sélectionnée(s)'"></span>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" x-on:click="copyText(@js(implode("\n", $imageUrls)))" class="rounded-lg border border-zinc-300 px-3 py-2 text-sm font-medium dark:border-zinc-600">Copier toutes les URL</button>
                <form id="landing-bulk-remove" method="post" action="{{ route('tenant.admin.content-pages.images.bulk-destroy', $page->uuid, absolute: false) }}" x-on:submit="if (!confirm('Retirer les images sélectionnées ? Les fichiers et l’historique sont conservés.')) $event.preventDefault()">
                    @csrf @method('delete')
                    <input type="hidden" name="expected_version" value="{{ $page->version }}">
                    <flux:button type="submit" variant="danger" x-bind:disabled="selectedImages.length === 0 || selectedImages.length > 50">Retirer la sélection</flux:button>
                </form>
            </div>
        </div>
        <p x-show="copied" class="text-sm font-medium text-emerald-700 dark:text-emerald-300" x-text="copied"></p>
        <p class="text-xs text-zinc-600 dark:text-zinc-400">Une image utilisée dans le HTML enregistré ou publié doit d’abord en être retirée. Le retrait conserve les fichiers et l’historique.</p>
        @error('media')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            @foreach ($media as $image)
                @php($imageUrl = route('tenant.storefront.landing.image', [$page->uuid, $image->uuid], absolute: false))
                @php($imageTag = '<img class="lp-image" src="'.$imageUrl.'" alt="Décrivez cette image">')
                <article class="grid min-w-0 gap-2 rounded-xl border border-zinc-200 p-3 dark:border-zinc-700" x-bind:class="selectedImages.includes(@js($image->uuid)) ? 'ring-2 ring-sky-500' : ''">
                    <div class="relative">
                        <a href="{{ $imageUrl }}" target="_blank" rel="noopener"><img src="{{ $imageUrl }}" alt="{{ $image->original_name }}" class="aspect-[4/3] w-full rounded-lg bg-zinc-100 object-contain dark:bg-zinc-800" loading="lazy"></a>
                        <label class="absolute left-2 top-2 flex items-center gap-1 rounded-md border border-zinc-200 bg-white p-2 text-zinc-900">
                            <input type="checkbox" form="landing-bulk-remove" name="media[]" value="{{ $image->uuid }}" x-model="selectedImages" x-bind:disabled="selectedImages.length >= 50 && !selectedImages.includes(@js($image->uuid))" aria-label="Sélectionner {{ $image->original_name }}">
                        </label>
                    </div>
                    <p class="truncate text-sm font-medium" title="{{ $image->original_name }}">{{ $image->original_name }}</p>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $image->width }} × {{ $image->height }} px · {{ number_format($image->size_bytes / 1024, 0, ',', ' ') }} Kio</p>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-md border px-2 py-1.5 text-xs font-medium" x-on:click="copyText(@js($imageUrl))">Copier URL</button>
                        <button type="button" class="rounded-md border px-2 py-1.5 text-xs font-medium" x-on:click="copyText(@js($imageTag))">Copier HTML</button>
                    </div>
                    <form method="post" action="{{ route('tenant.admin.content-pages.images.destroy', [$page->uuid, $image->uuid], absolute: false) }}" onsubmit="return confirm('Retirer cette image de la bibliothèque ?');">
                        @csrf @method('delete')
                        <input type="hidden" name="expected_version" value="{{ $page->version }}">
                        <button type="submit" class="text-sm font-medium text-red-700 underline dark:text-red-300">Retirer l’image</button>
                    </form>
                </article>
            @endforeach
        </div>
    @else
        <p class="rounded-lg bg-zinc-50 p-4 text-center text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">Aucune image importée. Ajoutez vos propres visuels avant de copier le prompt IA.</p>
    @endif
</section>
