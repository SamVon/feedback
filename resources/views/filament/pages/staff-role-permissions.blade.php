<x-filament-panels::page>
    <section class="eg-staff-role-editor" aria-labelledby="staff-role-heading">
        <header class="eg-staff-role-heading">
            <h1 id="staff-role-heading">{{ $this->getTitle() }}</h1>
            @unless ($this->creating)
                <x-filament::button tag="a" :href="$this::getUrl(['create' => 1])" icon="heroicon-o-plus">
                    {{ __('feedback.staff_role_create') }}
                </x-filament::button>
            @endunless
        </header>
        <form wire:submit="save">
            @if ($errors->any())
                <div class="eg-editor-errors" role="alert">
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif
            {{ $this->form }}
            <p class="eg-dashboard-muted">{{ __('feedback.staff_role_admin_hint') }}</p>
            <footer class="eg-editor-footer">
                <x-filament::button tag="a" :href="\App\Filament\Resources\UserResource::getUrl()" color="gray" outlined>
                    {{ __('feedback.other_question_cancel') }}
                </x-filament::button>
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ __('feedback.other_question_save') }}
                </x-filament::button>
            </footer>
        </form>
    </section>
</x-filament-panels::page>
