@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Profils locaux" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-5">
        <flux:heading size="xl">Profils et rôles</flux:heading>
        @if(session('status')) <flux:callout>{{ session('status') }}</flux:callout> @endif
        @if($errors->any()) <flux:callout variant="danger">{{ $errors->first() }}</flux:callout> @endif
        <div class="flex gap-4">
            <form method="GET"><input name="search" value="{{ request('search') }}" placeholder="Rechercher un profil" class="rounded border p-2 text-zinc-900"><button class="rounded border p-2">Rechercher</button></form>
            @can('create', \App\Models\Tenant\Roles\Role::class)<a class="underline" href="{{ route('tenant.admin.roles.create', absolute: false) }}">Créer un profil</a>@endcan
        </div>
        <div class="divide-y rounded border p-4">
            @forelse($roles as $role)
                <div class="flex flex-wrap items-center justify-between gap-4 py-3">
                    <div>
                        <a class="underline font-semibold" href="{{ route('tenant.admin.roles.show', $role, false) }}">{{ $role->label }}</a>
                        <p class="text-sm text-zinc-500">{{ $role->name }}</p>
                        @if ($role->is_system || $role->is_protected || $role->is_super_admin)
                            <span class="text-xs text-zinc-500">Profil système ; code et suppression protégés</span>
                        @endif
                    </div>
                    <span class="text-sm">{{ $role->users_count }} membre(s)</span>
                    <div class="flex flex-wrap items-center gap-2">
                        @can('update', $role)
                            <flux:button size="sm" :href="route('tenant.admin.roles.edit', $role, false)">Modifier</flux:button>
                        @endcan
                        @can('delete', $role)
                            <form method="POST" action="{{ route('tenant.admin.roles.destroy', $role, false) }}"
                                onsubmit="return confirm('Supprimer ce profil ? Les membres affectés perdront ce profil ; leurs autres rôles et permissions individuelles resteront inchangés.');">
                                @csrf @method('DELETE')
                                <input type="hidden" name="expected_state" value="{{ app(\App\Services\Tenant\Roles\RoleManager::class)->state($role) }}">
                                <flux:button size="sm" type="submit" variant="danger">Supprimer</flux:button>
                            </form>
                        @endcan
                    </div>
                </div>
            @empty <p>Aucun profil.</p> @endforelse
        </div>
        {{ $roles->links() }}
    </div>
</x-tenant::layouts.app>
