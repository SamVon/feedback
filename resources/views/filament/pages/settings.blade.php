<x-filament-panels::page>
    <section class="eg-settings-panel" aria-labelledby="settings-heading">
        <h1 id="settings-heading">{{ __('feedback.settings') }}</h1>
        <div class="eg-settings-grid">
            <a class="eg-settings-service-card" href="{{ \App\Filament\Resources\CustomerServiceResource::getUrl() }}">
                <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="eg-cs-icon" />
                <span>{{ 'Customer Service' }}</span>
            </a>
        </div>
    </section>
</x-filament-panels::page>
