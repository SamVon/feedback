<x-filament-panels::page>
    <section class="eg-settings-panel" aria-labelledby="settings-heading">
        <h1 id="settings-heading">{{ __('feedback.settings') }}</h1>
        <div class="eg-settings-grid">
            <a class="eg-settings-service-card" href="{{ \App\Filament\Resources\CustomerServiceResource::getUrl() }}">
                @include('filament.partials.customer-service-icon', ['service' => ['icon' => 'headset']])
                <span>Customer Service</span>
            </a>
            @if (\App\Filament\Resources\AuditResource::canViewAny())
                <a class="eg-settings-service-card" href="{{ \App\Filament\Resources\AuditResource::getUrl() }}">
                    <x-filament::icon icon="heroicon-o-shield-check" class="eg-cs-icon" />
                    <span>{{ __('feedback.audit') }}</span>
                </a>
            @endif
        </div>
    </section>
</x-filament-panels::page>
