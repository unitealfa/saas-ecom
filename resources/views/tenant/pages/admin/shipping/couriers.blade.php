<x-tenant::layouts.app title="Mes livreurs" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6 p-4 md:p-8">
        <header class="space-y-2">
            <flux:heading size="xl">Mes livreurs</flux:heading>
            <flux:text>Un livreur utilise un compte membre de cette boutique. Son nom et ses coordonnées viennent de ce compte, sans copie modifiable ni mot de passe stocké ici.</flux:text>
        </header>
        @if (session('status'))<p role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-900">{{ $errors->first() }}</div>@endif

        <section class="rounded-xl border p-5">
            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                <flux:heading size="lg">Ajouter un membre comme livreur</flux:heading>
                @can('viewAny', \App\Models\Tenant\Users\TeamInvitation::class)
                    @can('create', \App\Models\Tenant\Users\TeamInvitation::class)
                        <flux:button :href="route('tenant.admin.team.invitations.index', absolute: false)" variant="primary">
                            Inviter un membre comme livreur
                        </flux:button>
                    @endcan
                @endcan
            </div>
            @if ($members->isEmpty())
                <flux:text class="mt-2">Aucun membre admissible n’est disponible. Invitez puis activez le membre dans <a class="underline" href="{{ route('tenant.admin.team.invitations.index', absolute: false) }}">la gestion de l’équipe</a> avant de lui ouvrir l’accès livreur.</flux:text>
            @else
                <form method="POST" action="{{ route('tenant.admin.shipping.couriers.store', absolute: false) }}" class="mt-4 flex flex-col gap-3 sm:flex-row">
                    @csrf
                    <select name="user_uuid" required class="min-w-0 flex-1 rounded-lg border bg-transparent p-2">
                        <option value="">Choisir un membre vérifié</option>
                        @foreach ($members as $member)
                            <option value="{{ $member->uuid }}">{{ trim(($member->first_name ?? '').' '.$member->last_name) }} · {{ $member->email }}</option>
                        @endforeach
                    </select>
                    <flux:button type="submit" variant="primary">Ajouter le livreur</flux:button>
                </form>
            @endif
        </section>

        <section class="space-y-3">
            <flux:heading size="lg">Livreurs enregistrés</flux:heading>
            @forelse ($providers as $provider)
                <article class="rounded-xl border p-4">
                    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                        <div>
                            <h3 class="font-semibold">{{ $provider->user ? trim(($provider->user->first_name ?? '').' '.$provider->user->last_name) : $provider->name }}</h3>
                            <p class="text-sm">
                                {{ $provider->user ? ($provider->user->phone ?: 'Téléphone non renseigné') : ($provider->phone ?: 'Téléphone non renseigné') }}
                                · {{ $provider->user ? ($provider->user->email ?: 'E-mail non renseigné') : ($provider->email ?: 'E-mail non renseigné') }}
                            </p>
                            <p class="mt-1 text-sm">{{ $provider->quota_disabled_at !== null ? 'Hors quota' : ($provider->is_active ? 'Accès actif' : 'Accès désactivé') }}</p>
                        </div>
                        <form method="POST" action="{{ route('tenant.admin.shipping.couriers.update', $provider->uuid, false) }}" class="flex items-center gap-2">
                            @csrf @method('PATCH')
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="expected_state" value="{{ app(\App\Services\Tenant\Shipping\PrivateCourierManagement::class)->state($provider) }}">
                            <input type="hidden" name="is_active" value="{{ $provider->is_active ? 0 : 1 }}">
                            <flux:button type="submit" variant="{{ $provider->is_active ? 'danger' : 'primary' }}">{{ $provider->is_active ? 'Désactiver' : 'Activer' }}</flux:button>
                        </form>
                        @if ($provider->type === \App\Enums\Tenant\Shipping\ShippingProviderTypeEnum::EMPLOYEE && $provider->user)
                            @can('manageMembership', $provider->user)
                                <form method="POST" action="{{ route('tenant.admin.shipping.couriers.update', $provider->uuid, false) }}" class="mt-3" onsubmit="return confirm('Archiver le compte du membre et supprimer son accès livreur ? Ses commandes et son historique seront conservés.');">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="expected_state" value="{{ app(\App\Services\Tenant\Shipping\PrivateCourierManagement::class)->state($provider) }}">
                                    <flux:button type="submit" variant="danger">Supprimer le livreur</flux:button>
                                </form>
                            @endcan
                        @else
                            <form method="POST" action="{{ route('tenant.admin.shipping.couriers.update', $provider->uuid, false) }}" class="mt-3" onsubmit="return confirm('Supprimer ce profil livreur ? Les colis et leur historique seront conservés.');">
                                @csrf @method('PATCH')
                                <input type="hidden" name="action" value="remove">
                                <input type="hidden" name="expected_state" value="{{ app(\App\Services\Tenant\Shipping\PrivateCourierManagement::class)->state($provider) }}">
                                <flux:button type="submit" variant="danger">Supprimer le profil livreur</flux:button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="rounded-xl border border-dashed p-5 text-sm">Aucun livreur privé enregistré.</p>
            @endforelse
            {{ $providers->links() }}
        </section>
    </div>
</x-tenant::layouts.app>
