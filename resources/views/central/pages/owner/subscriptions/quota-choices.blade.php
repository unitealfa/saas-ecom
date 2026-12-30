<x-layouts::auth title="Choix des quotas">
    <section class="flex flex-col gap-5">
        <h1 class="aydra-heading text-2xl font-semibold">Choix des quotas</h1>
        @if (isset($unavailable))
            <flux:callout variant="danger" role="alert">{{ $unavailable }}</flux:callout>
            <flux:button :href="route('owner.quota-choices.show')">Réessayer</flux:button>
        @else
            @foreach ($errors->all() as $error)
                <flux:text role="alert">{{ $error }}</flux:text>
            @endforeach
            @if (session('quota_retry'))
                <flux:callout variant="danger" role="alert">{{ session('quota_retry') }}</flux:callout>
            @endif
            @if ($stage === 'confirm')
                <flux:heading>Confirmer vos choix</flux:heading>
                <flux:text>Les éléments cochés seront conservés ou réactivés. Les autres éléments proposés seront mis hors quota et pourront être réactivés si votre offre le permet.</flux:text>
                <form method="POST" action="{{ route('owner.quota-choices.finish') }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $version }}">
                    <flux:button type="submit" variant="primary">{{ session('quota_retry') ? 'Réessayer' : 'Appliquer mes choix' }}</flux:button>
                </form>
            @else
                @php
                    $headings = [
                        'shops' => 'Boutiques à conserver', 'roles' => 'Rôles à conserver',
                        'members' => 'Membres à conserver', 'products' => 'Produits à conserver',
                        'carriers' => 'Transporteurs à conserver', 'private_couriers' => 'Livreurs privés à conserver',
                    ];
                    $restoreInput = is_scalar(old('version')) && (string) old('version') === (string) $version;
                    $oldChoices = is_string(old('encoded_choices')) ? json_decode(old('encoded_choices'), true) : old('choices', []);
                @endphp
                <flux:heading>{{ $headings[$stage] }}</flux:heading>
                <flux:text>Cochez les éléments à conserver. Vos choix prendront effet après la confirmation finale.</flux:text>
                <form method="POST" id="quota-selection" action="{{ route('owner.quota-choices.save') }}" class="space-y-5">
                    @csrf
                    <input type="hidden" name="version" value="{{ $version }}">
                    @forelse ($groups as $key => $group)
                        <fieldset class="space-y-2">
                            <legend class="font-medium">{{ $group['label'] }}</legend>
                            <flux:text>{{ $group['limit'] === null ? 'Sans limite' : 'Maximum autorisé · '.$group['limit'] }}</flux:text>
                            @forelse ($group['items'] as $uuid => $item)
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" class="mt-1" name="choices[{{ $key }}][]" value="{{ $uuid }}"
                                        data-group="{{ $key }}" @checked($restoreInput ? in_array($uuid, (array) ($oldChoices[$key] ?? []), true) : $item['enabled'])>
                                    <span>{{ $item['label'] }} @unless ($item['enabled']) · Hors quota @endunless</span>
                                </label>
                            @empty
                                <flux:text>Aucun élément à sélectionner.</flux:text>
                            @endforelse
                        </fieldset>
                    @empty
                        <flux:text>Aucun élément à sélectionner à cette étape.</flux:text>
                    @endforelse
                    <input type="hidden" name="complete" value="1">
                    <flux:button type="submit" variant="primary">{{ session('quota_retry') ? 'Réessayer' : 'Enregistrer et continuer' }}</flux:button>
                </form>
                <script>
                    document.getElementById('quota-selection').addEventListener('formdata', function (event) {
                        const groups = {};
                        for (const input of this.querySelectorAll('[data-group]:checked')) {
                            (groups[input.dataset.group] ??= []).push(input.value);
                            event.formData.delete(input.name);
                        }
                        event.formData.set('encoded_choices', JSON.stringify(groups));
                    });
                </script>
            @endif
            @if ($stage !== 'shops')
                <form method="POST" action="{{ route('owner.quota-choices.restart') }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $version }}">
                    <flux:button type="submit">Recommencer la sélection</flux:button>
                </form>
            @endif
        @endif
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <flux:button type="submit" variant="ghost">Se déconnecter</flux:button>
        </form>
    </section>
</x-layouts::auth>
