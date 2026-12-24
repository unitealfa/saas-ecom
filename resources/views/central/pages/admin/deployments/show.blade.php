<x-layouts::app :title="__('Déploiement')">
    <div data-deployment-live data-live-url="{{ route('central.deployments.show-live', $deployment) }}">
        <p data-live-status role="status" class="aydra-muted mb-3 text-sm">Actualisation automatique toutes les 5 secondes.</p>
        @if (session('status'))<flux:callout role="status">{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<flux:callout variant="danger" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</flux:callout>@endif
        <div data-live-part="detail">@include('central.pages.admin.deployments.live-detail')</div>
    </div>
</x-layouts::app>
