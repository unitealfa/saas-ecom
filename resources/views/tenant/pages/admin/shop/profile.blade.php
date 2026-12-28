<x-tenant::layouts.app :title="($visualIdentity ?? false) ? __('Identité visuelle') : __('Profil de la boutique')" :shop-name="$shop->shop_name" :user-name="$userName">
    @if ($visualIdentity ?? false)
    <div class="mx-auto w-full max-w-6xl min-w-0 space-y-6 text-black dark:text-white">
        <header class="rounded-[10px] border border-[#c6c6ce] bg-white p-5 dark:border-[#303030] dark:bg-[#101010] sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="min-w-0 space-y-1">
                    <h1 class="text-2xl font-bold tracking-tight">Identité visuelle</h1>
                    <p class="text-sm text-[#45464e] dark:text-neutral-300">Personnalisez le logo et l’icône affichés sur toutes les pages de votre boutique.</p>
                </div>
                <a href="{{ route('tenant.home', absolute: false) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Voir la boutique <flux:icon.arrow-up-right class="size-4" /></a>
            </div>
        </header>
        <div class="rounded-md border border-[#c6c6ce] bg-[#e7eff1] p-4 text-sm text-[#45464e] dark:border-[#303030] dark:bg-[#171717] dark:text-neutral-300">Les images enregistrées sont publiques. Leur remplacement ne modifie ni les templates choisis ni le contenu de vos pages.</div>
        @if (session('status')) <flux:callout>{{ session('status') }}</flux:callout> @endif
        @if ($errors->any())
            <div role="alert" class="rounded-md border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"><strong>Enregistrement refusé :</strong><ul class="mt-2 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
        @endif
        @can('update', $shop)
            @can('branding', $shop)
                <form action="{{ route('tenant.admin.storefront.identity.update', absolute: false) }}" method="POST" enctype="multipart/form-data" class="space-y-6">
                    @csrf @method('PUT')
                    <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                    <section class="space-y-4 rounded-[10px] border border-[#c6c6ce] bg-white p-5 dark:border-[#303030] dark:bg-[#101010] sm:p-6">
                        <h2 class="text-base font-semibold">Logo et favicon</h2>
                        <p class="text-sm text-[#45464e] dark:text-neutral-300">Le logo identifie votre boutique. Le favicon apparaît dans l’onglet du navigateur.</p>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <label class="block min-w-0 text-sm font-medium rounded-md border border-dashed border-[#c6c6ce] bg-[#f2fbfd] p-4 dark:border-[#303030] dark:bg-[#171717]">Logo PNG/JPEG/WebP (max. 2 Mo)
                                    @if ($shop->logoMedia)<img class="my-2 h-20 max-w-full object-contain" alt="Logo actuel" src="{{ route('tenant.shop-profile.branding', ['kind'=>'logo','v'=>$shop->logoMedia->uuid], false) }}">@else<p class="mt-3 text-xs text-[#45464e] dark:text-neutral-300">Aucun fichier actuellement enregistré.</p>@endif
                                    <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="mt-3 block w-full min-w-0 text-sm text-[#45464e] file:mr-3 file:rounded-md file:border-0 file:bg-[#e7eff1] file:px-3 file:py-2 file:text-sm file:font-medium file:text-black hover:file:bg-[#dbe4e6] dark:text-neutral-300 dark:file:bg-[#262626] dark:file:text-white dark:hover:file:bg-[#303030]">
                                    @error('logo')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                                </label>
                                <label class="block min-w-0 text-sm font-medium rounded-md border border-dashed border-[#c6c6ce] bg-[#f2fbfd] p-4 dark:border-[#303030] dark:bg-[#171717]">Favicon PNG/JPEG/WebP (max. 1 Mo)
                                    @if ($shop->faviconMedia)<img class="my-2 h-12 w-12 object-contain" alt="Favicon actuel" src="{{ route('tenant.shop-profile.branding', ['kind'=>'favicon','v'=>$shop->faviconMedia->uuid], false) }}">@else<p class="mt-3 text-xs text-[#45464e] dark:text-neutral-300">Aucun fichier actuellement enregistré.</p>@endif
                                    <input type="file" name="favicon" accept="image/png,image/jpeg,image/webp" class="mt-3 block w-full min-w-0 text-sm text-[#45464e] file:mr-3 file:rounded-md file:border-0 file:bg-[#e7eff1] file:px-3 file:py-2 file:text-sm file:font-medium file:text-black hover:file:bg-[#dbe4e6] dark:text-neutral-300 dark:file:bg-[#262626] dark:file:text-white dark:hover:file:bg-[#303030]">
                                    @error('favicon')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                                </label>
                            </div>
                    </section>
                    <div class="flex flex-wrap items-center justify-between gap-4 border-t border-[#c6c6ce] py-4 dark:border-[#303030]">
                        <p class="text-sm text-[#45464e] dark:text-neutral-300">Choisissez au moins une image à remplacer.</p>
                        <button type="submit" class="rounded-md bg-black px-5 py-2.5 text-sm font-semibold text-white hover:bg-[#262626] dark:bg-white dark:text-black dark:hover:bg-neutral-200">Enregistrer l’identité visuelle</button>
                    </div>
                </form>
            @else
                <p class="rounded-md border border-[#c6c6ce] bg-white p-4 text-sm dark:border-[#303030] dark:bg-[#101010]">Votre rôle ne permet pas de modifier les fichiers d’identité visuelle.</p>
            @endcan
        @else
            <p class="rounded-md border border-[#c6c6ce] bg-white p-4 text-sm dark:border-[#303030] dark:bg-[#101010]">Votre rôle ne permet pas de modifier le profil.</p>
        @endcan
    </div>
    @else
    <div class="mx-auto w-full max-w-6xl min-w-0 space-y-6 text-black dark:text-white">
        <header class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
            <div class="flex flex-wrap items-start justify-between gap-4 p-5 sm:p-6">
                <div class="min-w-0 space-y-1">
                    <h1 class="text-2xl font-bold tracking-tight">Profil de la boutique</h1>
                    <p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Gérez vos coordonnées publiques et les paramètres de votre boutique.</p>
                </div>
                <a href="{{ route('tenant.home', absolute: false) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">
                    Voir la boutique <flux:icon.arrow-up-right class="size-4" />
                </a>
            </div>
            <div class="border-t border-[#c6c6ce] px-5 py-3 dark:border-[#303030] sm:px-6">
                <nav aria-label="Paramètres de la boutique" class="flex min-w-0 flex-wrap gap-1 rounded-md bg-[#e7eff1] p-1 dark:bg-[#171717]">
                    <a href="{{ route('tenant.admin.shop.profile', absolute: false) }}" aria-current="page" class="rounded border border-[#c6c6ce] bg-white px-4 py-2 text-sm font-semibold text-black shadow-sm dark:border-[#303030] dark:bg-black dark:text-white">Profil</a>
                    @can('viewAny', [\App\Models\Tenant\Shop\ShopAddress::class, $shop])
                        <a href="{{ route('tenant.admin.shop.addresses.index', absolute: false) }}" class="rounded border border-transparent px-4 py-2 text-sm font-medium text-[#45464e] transition-colors hover:bg-white/70 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white">Adresses et horaires</a>
                    @endcan
                    @can('viewAny', [\App\Models\Tenant\Shop\ShopSocialLink::class, $shop])
                        <a href="{{ route('tenant.admin.shop.social-links.index', absolute: false) }}" class="rounded border border-transparent px-4 py-2 text-sm font-medium text-[#45464e] transition-colors hover:bg-white/70 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white">Réseaux sociaux</a>
                    @endcan
                </nav>
            </div>
        </header>
        <section aria-label="Identité de la boutique" class="flex min-w-0 flex-wrap items-center justify-between gap-4 rounded-[10px] border border-[#c6c6ce] bg-white p-5 dark:border-[#303030] dark:bg-[#101010] sm:p-6">
            <div class="flex min-w-0 items-center gap-4">
                <div class="flex size-14 shrink-0 items-center justify-center rounded-md border border-[#c6c6ce] bg-[#e7eff1] dark:border-[#303030] dark:bg-[#171717]">
                    <flux:icon.building-storefront class="size-6" />
                </div>
                <div class="min-w-0">
                    <p class="text-xs font-medium text-[#45464e] dark:text-neutral-300">Nom de la boutique</p>
                    <p class="mt-1 break-words text-lg font-semibold">{{ $shop->shop_name }}</p>
                </div>
            </div>
            @if (! ($visualIdentity ?? false) && \App\Services\Tenant\Authorization\TenantAccess::isOwner(auth('tenant')->user()))
                @can('update', $shop)
                    <form action="{{ route('tenant.admin.shop.profile.rename', absolute: false) }}" method="POST" class="flex flex-wrap items-end gap-2">
                        @csrf @method('PUT')
                        <input type="hidden" name="expected_profile_version" value="{{ $shop->central_profile_version }}">
                        <label class="text-sm">Modifier le nom <input name="shop_name" value="{{ old('shop_name', $shop->shop_name) }}" required maxlength="255" class="block rounded-md border px-3 py-2 dark:bg-black"></label>
                        <button type="submit" class="rounded-md bg-black px-4 py-2 text-sm text-white dark:bg-white dark:text-black">Enregistrer</button>
                    </form>
                @endcan
            @endif
        </section>
        @if (session('status'))
            <flux:callout>{{ session('status') }}</flux:callout>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-md border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                <strong>Enregistrement refusé :</strong>
                <ul class="mt-2 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
            </div>
        @endif
        @can('update', $shop)
            <form action="{{ route('tenant.admin.shop.profile.update', absolute: false) }}" method="POST" class="min-w-0 space-y-6">
                @csrf @method('PUT')
                <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                <section aria-labelledby="profile-contact" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
                    <header class="border-b border-[#c6c6ce] px-5 py-4 dark:border-[#303030] sm:px-6">
                        <h2 id="profile-contact" class="text-base font-semibold">Informations générales</h2>
                        <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Les informations publiques permettent aux visiteurs de connaître et de contacter votre boutique.</p>
                    </header>
                    <div class="space-y-5 p-5 sm:p-6">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <label class="block min-w-0 text-sm font-medium">Type d'activité
                                <input name="business_type" required maxlength="255" value="{{ old('business_type', $shop->business_type) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('business_type')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                            <label class="block min-w-0 text-sm font-medium">Courriel public
                                <input name="contact_email" type="email" maxlength="255" value="{{ old('contact_email', $shop->contact_email) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('contact_email')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                            <label class="block min-w-0 text-sm font-medium">Téléphone public
                                <input name="contact_phone" maxlength="255" value="{{ old('contact_phone', $shop->contact_phone) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('contact_phone')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                        </div>
                        <label class="block min-w-0 text-sm font-medium">Description courte
                            <span id="description-help" class="mt-1 block text-sm font-normal leading-5 text-[#45464e] dark:text-neutral-300">Présentez votre activité en quelques mots. Visible en bas de page et parfois sur l’accueil.</span>
                            <textarea name="description" rows="2" maxlength="2000" aria-describedby="description-help" placeholder="Ex. : Des vêtements et accessoires pour toute la famille." class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">{{ old('description', $shop->description) }}</textarea>
                            @error('description')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                        <label class="block min-w-0 text-sm font-medium">À propos
                            <span id="about-help" class="mt-1 block text-sm font-normal leading-5 text-[#45464e] dark:text-neutral-300">Racontez votre histoire. Visible dans « À propos », en bas de page.</span>
                            <textarea name="about" rows="5" maxlength="10000" aria-describedby="about-help" placeholder="Ex. : Notre boutique sélectionne des articles de qualité depuis 2020." class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">{{ old('about', $shop->about) }}</textarea>
                            @error('about')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                    </div>
                </section>
                <section aria-labelledby="profile-advanced" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
                    <header class="border-b border-[#c6c6ce] px-5 py-4 dark:border-[#303030] sm:px-6">
                        <h2 id="profile-advanced" class="text-base font-semibold">Paramètres avancés</h2>
                        <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Configurez les préférences régionales et la durée de conservation du panier invité.</p>
                    </header>
                    <div class="space-y-5 p-5 sm:p-6">
                        <div class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                            <input type="hidden" name="checkout_requires_account" value="0">
                            <label class="flex cursor-pointer items-start gap-3">
                                <input type="checkbox" role="switch" name="checkout_requires_account" value="1" class="mt-1 size-5 accent-indigo-600" @checked((bool) old('checkout_requires_account', $shop->checkout_requires_account))>
                                <span><span class="block font-semibold">Exiger un compte client pour commander</span>
                                    <span class="mt-1 block text-sm text-zinc-600 dark:text-zinc-300">Désactivé par défaut. Une commande invitée ne sera pas associée à un compte client.</span>
                                </span>
                            </label>
                            @error('checkout_requires_account')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <label class="block min-w-0 text-sm font-medium">Langue
                                <input name="locale" required maxlength="10" value="{{ old('locale', $shop->locale) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('locale')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                            <label class="block min-w-0 text-sm font-medium">Fuseau horaire
                                <input name="timezone" required value="{{ old('timezone', $shop->timezone) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('timezone')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                            <label class="block min-w-0 text-sm font-medium">Durée du panier invité (jours)
                                <input type="number" name="cart_lifetime_days" required min="1" value="{{ old('cart_lifetime_days', $shop->cart_lifetime_days) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                @error('cart_lifetime_days')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                        </div>
                    </div>
                </section>
                <div class="flex flex-wrap items-center justify-between gap-4 border-t border-[#c6c6ce] py-4 dark:border-[#303030]">
                    <p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Vérifiez vos informations avant d’enregistrer.</p>
                    <button type="submit" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-md bg-black px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-[#262626] focus-visible:outline-2 focus-visible:outline-offset-2 dark:bg-white dark:text-black dark:hover:bg-neutral-200">
                        Enregistrer le profil
                    </button>
                </div>
            </form>
        @else
            <p class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010] p-5 text-sm">Votre rôle autorise la consultation, mais pas la modification de ce profil.</p>
        @endcan
    </div>
    @endif
</x-tenant::layouts.app>
