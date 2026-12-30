<x-layouts::app :title="__('Déploiements')">
    <section class="mx-auto flex w-full max-w-screen-2xl flex-col gap-6"
        data-deployment-live data-live-url="{{ route('central.deployments.live', request()->only(['search', 'status', 'operation', 'sort', 'direction', 'page'])) }}">
        <header class="space-y-2"><h1 class="aydra-heading text-3xl font-semibold tracking-tight sm:text-4xl">Déploiements des bases boutiques</h1><p class="aydra-muted max-w-2xl text-sm sm:text-base">Suivez la création et les mises à jour techniques. Les opérations sont exécutées par le worker central, sans créer de nouvelle boutique.</p></header>
        <p data-live-status role="status" class="aydra-muted text-sm">Actualisation automatique toutes les 5 secondes.</p>
        @if (session('status'))<flux:callout role="status">{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<flux:callout variant="danger" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</flux:callout>@endif
        @if ($canScheduleMigration)
            <div data-live-part="available">@include('central.pages.admin.deployments.live-available')</div>
            <section class="aydra-users-panel p-5 sm:p-6">
                <h2 class="aydra-heading text-lg font-semibold">Migrations automatiques</h2>
                @if ($migrationSchedule === null)
                    <p class="aydra-muted mt-2">Appliquez la migration de la base centrale pour configurer la programmation.</p>
                @else
                    <p class="aydra-muted mt-2">Chaque jour à l’heure choisie, les boutiques nécessitant une migration sont mises en file. La date de début est facultative. La migration manuelle reste disponible.</p>
                    <form method="POST" action="{{ route('central.deployments.schedule') }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="version" value="{{ $migrationSchedule->version }}">
                        <flux:select name="enabled" label="Programmation">
                            <option value="0" @selected(! $migrationSchedule->enabled)>Désactivée</option>
                            <option value="1" @selected($migrationSchedule->enabled)>Activée</option>
                        </flux:select>
                        <flux:input type="date" name="start_date" label="Date de début (facultative)" :value="old('start_date', $migrationSchedule->start_date)" />
                        <flux:input type="time" name="run_time" label="Heure quotidienne" :value="old('run_time', $migrationSchedule->run_time)" />
                        <flux:select name="timezone" label="Fuseau horaire">
                            @foreach (timezone_identifiers_list() as $timezone)
                                <option value="{{ $timezone }}" @selected(old('timezone', $migrationSchedule->timezone ?? config('app.timezone')) === $timezone)>{{ $timezone }}</option>
                            @endforeach
                        </flux:select>
                        @if ($migrationAutoApplyAvailable)
                            <div class="w-full">
                                <input type="hidden" name="auto_apply" value="0">
                                <flux:checkbox name="auto_apply" value="1" :checked="(bool) ($migrationSchedule->auto_apply ?? false)"
                                    label="Mettre automatiquement en file les migrations en attente" />
                                <p class="aydra-muted mt-1 text-sm">Le scheduler vérifie chaque minute les boutiques provisionnées en retard et met leur migration à jour en file, sans relancer les échecs ni les opérations déjà en cours.</p>
                            </div>
                        @else
                            <p class="aydra-muted w-full text-sm">Appliquez la migration centrale de programmation pour activer le lancement automatique des migrations en attente.</p>
                        @endif
                        <flux:button type="submit" variant="primary">Enregistrer</flux:button>
                    </form>
                @endif
            </section>
        @endif
        <section class="aydra-users-panel p-5 sm:p-6" aria-labelledby="deployment-search"><h2 id="deployment-search" class="aydra-heading text-lg font-semibold">Rechercher un déploiement</h2><p class="aydra-muted mt-1 text-sm">Les suggestions proviennent des boutiques affichées sur cette page.</p>
            <form method="GET" action="{{ route('central.deployments.index') }}" class="mt-5 flex flex-wrap items-end gap-3">
                <flux:input name="search" :value="request('search')" label="Boutique" type="search" icon="magnifying-glass" placeholder="Nom de la boutique" list="deployment-suggestions" class="min-w-0 flex-1 sm:min-w-72" />
                <datalist id="deployment-suggestions">@foreach ($deployments as $deployment) @if ($deployment->tenant?->shop_name)<option value="{{ $deployment->tenant->shop_name }}"></option>@endif @endforeach</datalist>
                <div class="w-full sm:w-48" x-data="{ value: '', label: '' }" data-value="{{ request('status', '') }}" data-label="{{ \App\Enums\Central\Deployments\StatusEnum::tryFrom((int) request('status'))?->label() ?? 'Tous les états' }}" x-init="value = $el.dataset.value; label = $el.dataset.label"><label id="deployment-status-label" class="mb-2 block text-sm font-medium">État</label><input type="hidden" name="status" :value="value" value="{{ request('status', '') }}"><flux:dropdown><flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="deployment-status-label deployment-status-value"><span id="deployment-status-value" x-text="label">Tous les états</span></flux:button><flux:menu><flux:menu.item type="button" data-value="" @click="value = $el.dataset.value; label = $el.textContent.trim()">Tous les états</flux:menu.item>@foreach (\App\Enums\Central\Deployments\StatusEnum::cases() as $status)<flux:menu.item type="button" data-value="{{ $status->value }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $status->label() }}</flux:menu.item>@endforeach</flux:menu></flux:dropdown></div>
                <div class="w-full sm:w-56" x-data="{ value: '', label: '' }" data-value="{{ request('operation', '') }}" data-label="{{ \App\Enums\Central\Deployments\OperationEnum::tryFrom((int) request('operation'))?->label() ?? 'Toutes les opérations' }}" x-init="value = $el.dataset.value; label = $el.dataset.label"><label id="deployment-operation-label" class="mb-2 block text-sm font-medium">Opération</label><input type="hidden" name="operation" :value="value" value="{{ request('operation', '') }}"><flux:dropdown><flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="deployment-operation-label deployment-operation-value"><span id="deployment-operation-value" x-text="label">Toutes les opérations</span></flux:button><flux:menu><flux:menu.item type="button" data-value="" @click="value = $el.dataset.value; label = $el.textContent.trim()">Toutes les opérations</flux:menu.item>@foreach (\App\Enums\Central\Deployments\OperationEnum::cases() as $operation)<flux:menu.item type="button" data-value="{{ $operation->value }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $operation->label() }}</flux:menu.item>@endforeach</flux:menu></flux:dropdown></div>
                @if (request()->filled('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="direction" value="{{ request('direction', 'asc') }}">@endif
                <flux:button type="submit" variant="primary">Rechercher</flux:button><flux:button :href="route('central.deployments.index')">Effacer</flux:button>
            </form>
        </section>
        <div data-live-part="list">@include('central.pages.admin.deployments.live-list')</div>
    </section>
</x-layouts::app>
