<div class="eg-other-question-filter-search">
    <label for="other-question-search">{{ __('feedback.question_search_placeholder') }}</label>
    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
        <x-filament::input id="other-question-search" type="search" wire:model.live.debounce.500ms="tableSearch" :placeholder="__('feedback.question_search_placeholder')" />
    </x-filament::input.wrapper>
</div>
