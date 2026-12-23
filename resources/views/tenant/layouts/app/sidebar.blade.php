@props(['title' => null, 'shopName' => null, 'userName' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <style>
            .aydra-tenant-main, .aydra-tenant-main > [data-page-content] { min-width: 0; }
            .aydra-appearance-main { padding: 0 !important; min-width: 0; }
            .aydra-appearance-main > [data-page-content] { width: 100%; min-width: 0; }
            .aydra-appearance-main > [data-page-loading] { padding: 24px; }
            .aydra-editor { container-type: inline-size; width: 100%; min-width: 0; }
            .aydra-editor > form { display: flex; flex-direction: column; min-width: 0; }
            .aydra-editor-grid { display: grid; grid-template-columns: minmax(0, 1fr); flex: 1; min-width: 0; }
            .aydra-editor-grid > section { min-width: 0; }
            .aydra-editor iframe { display: block; width: 100%; min-width: 0; }
            .aydra-editor .aydra-preview-shell:fullscreen { max-width: none; border-radius: 0; }
            .aydra-editor .aydra-preview-shell:fullscreen iframe { min-height: 0; flex: 1 1 0%; height: auto; }
            @@container (min-width: 800px) {
                .aydra-editor-grid { grid-template-columns: minmax(260px, 1fr) minmax(0, 2fr); }
                .aydra-editor-controls { border-bottom-width: 0; border-inline-end-width: 1px; }
            }
            @@media (min-width: 1024px) {
                .aydra-editor > form { min-height: 100dvh; }
            }
            @@container (max-width: 479px) {
                .aydra-editor > form > header, .aydra-editor-controls { padding: 16px; }
                .aydra-editor select { max-width: 100%; }
            }
        </style>
    </head>
    <body class="min-h-screen bg-[#f2fbfd] text-[#151d1f] dark:bg-[#101a3b] dark:text-[#f5f8ff]">
        <div x-data="tenantSidebar" :class="{ 'is-mini': mini && !mobile }" data-hs-layout-splitter='{"isSplittersAddedManually": true}'>
          <div class="aydra-tenant-shell" data-hs-layout-splitter-horizontal-group>
            <x-tenant::layouts.app.preline-sidebar :shop-name="$shopName" :user-name="$userName">
                <x-slot:navigation>{{ $navigation ?? '' }}</x-slot:navigation>
            </x-tenant::layouts.app.preline-sidebar>
            <div class="hs-layout-splitter-control aydra-tenant-resize" role="separator" aria-label="Redimensionner le menu" aria-orientation="vertical" tabindex="0" @keydown.left.prevent="resize(-2)" @keydown.right.prevent="resize(2)"></div>
            <div data-hs-layout-splitter-item='{"dynamicSize": 80, "minSize": 30}' class="aydra-tenant-content">
                <header class="aydra-tenant-header">
                    <button type="button" class="aydra-tenant-icon-button lg:hidden" data-hs-overlay="#tenant-sidebar" aria-label="Ouvrir le menu" aria-controls="tenant-sidebar" aria-expanded="false"><flux:icon.bars-3 class="size-5" /></button>
                    <button type="button" class="aydra-tenant-icon-button max-lg:hidden" @click="toggle()" :aria-label="mini ? 'Développer le menu' : 'Réduire le menu'" :title="mini ? 'Développer le menu' : 'Réduire le menu'" aria-controls="tenant-sidebar" :aria-expanded="!mini">
                        <flux:icon.chevron-right x-show="mini" x-cloak class="size-5" />
                        <flux:icon.chevron-left x-show="!mini" class="size-5" />
                    </button>
                    <span x-show="mini || mobile" x-cloak class="min-w-0 truncate text-sm font-semibold">{{ $shopName }}</span>
                    <div class="grow"></div>
                    <button type="button" x-on:click="$flux.appearance = $flux.dark ? 'light' : 'dark'" :aria-label="$flux.dark ? 'Activer le mode clair' : 'Activer le mode sombre'" class="aydra-tenant-icon-button">
                        <flux:icon.moon class="size-5 dark:hidden" /><flux:icon.sun class="hidden size-5 dark:block" />
                    </button>
                    @if (auth('tenant')->check())
                        <x-tenant::components.account-summary :name="$userName ?? trim(auth('tenant')->user()->first_name.' '.auth('tenant')->user()->last_name)" :header="true" />
                    @endif
                </header>
                <main class="aydra-tenant-main min-w-0 {{ request()->routeIs('tenant.admin.storefront.index') ? 'aydra-appearance-main' : '' }}">
                    <div data-page-content>{{ $slot }}</div>
                    <div data-page-loading hidden>@include('partials.loading-skeleton')</div>
                </main>
            </div>
          </div>
        </div>
        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.flash-toasts')
        @fluxScripts
    </body>
</html>
