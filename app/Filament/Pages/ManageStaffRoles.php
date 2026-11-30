<?php

namespace App\Filament\Pages;

use App\Application\Access;
use App\Application\StaffRoles;
use App\Filament\Resources\UserResource;
use App\Models\StaffRole;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ManageStaffRoles extends Page
{
    protected string $view = 'filament.pages.staff-role-permissions';

    protected static ?string $slug = 'users/roles';

    protected static bool $shouldRegisterNavigation = false;

    public ?array $data = [];

    #[Locked]
    public bool $creating = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('users.manage') ?? false;
    }

    public function mount(): void
    {
        Access::check(auth()->user(), 'users.manage');
        $this->creating = request()->boolean('create');
        $this->form->fill();
        $code = request()->query('role');
        if (! $this->creating && is_string($code) && $code !== '') {
            $this->loadRole($code);
        }
    }

    public function getTitle(): string
    {
        return __($this->creating ? 'feedback.staff_role_create' : 'feedback.staff_role_edit');
    }

    public function getHeading(): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getBreadcrumbs(): array
    {
        return [UserResource::getUrl() => __('feedback.staff_users')];
    }

    public function form(Schema $schema): Schema
    {
        $groups = collect(StaffRoles::permissionGroups())->map(function (array $permissions, string $group): Section {
            $labels = __('feedback.staff_permission_labels');

            return Section::make(__('feedback.staff_capabilities.'.$group))->schema([
                CheckboxList::make('permission_groups.'.$group)->hiddenLabel()->columns(1)
                    ->options(array_combine($permissions, array_map(fn (string $permission): string => $labels[$permission], $permissions)))
                    ->default([]),
            ])->extraAttributes(['class' => 'eg-role-permission-group']);
        })->values()->all();

        return $schema->statePath('data')->components([
            Select::make('role_code')->label(__('feedback.staff_choose_role'))->placeholder(__('feedback.staff_choose_role'))
                ->options(fn (): array => StaffRoles::editableOptions())->required(! $this->creating)->visible(! $this->creating)
                ->live()->afterStateUpdated(fn (?string $state) => $this->loadRole($state)),
            Hidden::make('revision'),
            TextInput::make('name')->label(__('feedback.staff_role_name'))->required()->maxLength(255)
                ->visible(fn (Get $get): bool => $this->creating || filled($get('role_code'))),
            Grid::make(['default' => 1, 'md' => 3])->schema($groups)
                ->visible(fn (Get $get): bool => $this->creating || filled($get('role_code'))),
        ]);
    }

    public function loadRole(?string $code): void
    {
        Access::check(auth()->user(), 'users.manage');
        abort_if($code === 'super_admin', 403);
        if (blank($code)) {
            $this->form->fill();

            return;
        }
        $role = StaffRole::findOrFail($code);
        $groups = collect(StaffRoles::permissionGroups())
            ->map(fn (array $options): array => array_values(array_intersect($role->permissions, $options)))->all();
        $this->form->fill([
            'role_code' => $role->code, 'name' => $role->name,
            'revision' => $role->revision, 'permission_groups' => $groups,
        ]);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        Access::check(auth()->user(), 'users.manage');
        $data = $this->form->getState();
        try {
            $role = app(StaffRoles::class)->save(auth()->user(), [
                'name' => $data['name'], 'revision' => $data['revision'] ?? null,
                'permissions' => collect($data['permission_groups'] ?? [])->flatten()->values()->all(),
            ], $this->creating ? null : $data['role_code']);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors['data.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }

        Notification::make()->success()->title(__('feedback.staff_role_saved'))->send();
        if ($this->creating) {
            $this->redirect(static::getUrl(['role' => $role->code]));

            return;
        }
        $this->loadRole($role->code);
    }
}
