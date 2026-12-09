<x-filament-panels::page>
    <section class="eg-settings-panel" aria-labelledby="settings-heading">
        <h1 id="settings-heading">{{ __('feedback.settings') }}</h1>
        <div class="eg-settings-grid">
            <a class="eg-settings-service-card" href="{{ \App\Filament\Pages\FeedbackCenter::getUrl() }}">
                <x-filament::icon icon="heroicon-o-squares-2x2" class="eg-cs-icon" />
                <span>{{ __('feedback.feedback_center') }}</span>
            </a>
        </div>
    </section>
</x-filament-panels::page>
