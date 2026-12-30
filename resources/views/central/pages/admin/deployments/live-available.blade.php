@if ($canScheduleMigration)
            <section class="aydra-users-panel p-5 sm:p-6">
                <h2 class="aydra-heading text-lg font-semibold">Migrations manuelles</h2>
                @if ($availableMigrations->isEmpty())
                    <p class="aydra-muted mt-2">Aucune migration disponible pour le moment.</p>
                @else
                    <p class="aydra-muted mt-2">{{ $availableMigrations->count() }} boutique(s) peuvent être mises à jour. Vous pouvez les lancer séparément ou toutes les mettre en file.</p>
                    <ul class="mt-4 divide-y divide-zinc-200 rounded border dark:divide-zinc-700">
                        @foreach ($availableMigrations as $availableMigration)
                            <li class="flex flex-wrap items-center justify-between gap-3 p-3">
                                <div>
                                    <p class="aydra-heading font-medium">{{ $availableMigration->tenant->shop_name }}</p>
                                    <p class="aydra-muted text-sm">{{ $availableMigration->tenant->schema_version }} → {{ $latestMigrationVersion }}</p>
                                </div>
                                <form method="POST" action="{{ route('central.deployments.migrate', $availableMigration) }}" class="flex items-center gap-2" x-data x-on:submit="if (! window.confirm('Lancer la migration de cette boutique ? Elle sera temporairement indisponible.')) $event.preventDefault()">
                                    @csrf
                                    <input type="hidden" name="expected_state" value="{{ $availableMigration->managementState() }}">
                                    <input type="hidden" name="target_version" value="{{ $latestMigrationVersion }}">
                                    <flux:button type="submit" variant="primary">Migrer cette boutique</flux:button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                    <flux:modal.trigger name="confirm-available-migrations">
                        <flux:button type="button" variant="primary" class="mt-4">Lancer toutes les migrations disponibles</flux:button>
                    </flux:modal.trigger>
                    <flux:modal name="confirm-available-migrations" class="max-w-xl">
                        <div class="space-y-4">
                            <flux:heading size="lg">Confirmer les migrations</flux:heading>
                            <flux:text>Ces boutiques seront temporairement indisponibles pendant leur mise à jour :</flux:text>
                            <ul class="max-h-64 list-disc overflow-y-auto pl-6">
                                @foreach ($availableMigrations as $availableMigration)
                                    <li>{{ $availableMigration->tenant->shop_name }}</li>
                                @endforeach
                            </ul>
                            <div class="flex flex-wrap justify-end gap-2">
                                <flux:modal.close><flux:button type="button">Annuler</flux:button></flux:modal.close>
                                <form method="POST" action="{{ route('central.deployments.migrate-available') }}">
                                    @csrf
                                    <input type="hidden" name="expected_state" value="{{ $migrationListState }}">
                                    <flux:button type="submit" variant="primary">Confirmer et lancer</flux:button>
                                </form>
                            </div>
                        </div>
                    </flux:modal>
                @endif
            </section>
@endif
