<?php

namespace App\Filament\Resources;

use App\Application\StaffRoles;
use App\Application\StaffUsers;
use App\Filament\Pages\ManageStaffRoles;
use App\Filament\Support\ReadOnlyResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

class UserResource extends ReadOnlyResource
{
    protected static ?string $model = User::class;

    protected static string $permission = 'users.manage';

    protected static ?string $navigationLabel = 'staff_users';

    public static function getNavigationIcon(): Htmlable
    {
        return view('filament.partials.user-settings-icon');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('feedback.nav_administration');
    }

    public static function table(Table $table): Table
    {
        return $table->searchPlaceholder(__('feedback.staff_search'))->columns([
            TextColumn::make('name')->label(__('feedback.staff_name'))->searchable()->sortable(),
            TextColumn::make('email')->label(__('feedback.staff_email'))->searchable(),
            TextColumn::make('role')->label(__('feedback.staff_role'))
                ->state(fn (User $record): string => StaffRoles::options()[$record->staffRole() ?? ''] ?? __('feedback.staff_legacy_permissions'))
                ->badge()->wrap(),
            IconColumn::make('active')->label(__('feedback.staff_active'))->boolean(),
            TextColumn::make('updated_at')->label(__('feedback.staff_updated'))->dateTime('d/m/Y H:i', 'Asia/Vientiane')->sortable(),
        ])->defaultSort('name')->paginated([10, 25, 50])
            ->headerActions([
                Action::make('createStaff')->label(__('feedback.staff_create'))->icon('heroicon-o-plus')
                    ->extraAttributes(['class' => 'eg-staff-create'])
                    ->authorize(fn (): bool => auth()->user()->can('users.manage'))
                    ->modalHeading(__('feedback.staff_create'))->modalSubmitActionLabel(__('feedback.other_question_save'))
                    ->modalCancelActionLabel(__('feedback.other_question_cancel'))
                    ->schema(static::fields(creating: true))
                    ->action(function (Action $action, array $data): void {
                        static::saveStaff($action, $data);
                    })
                    ->successNotificationTitle(__('feedback.staff_saved')),
                ActionGroup::make([
                    Action::make('editRoles')->label(__('feedback.staff_role_edit'))->icon('heroicon-o-plus')
                        ->authorize(fn (): bool => auth()->user()->can('users.manage'))
                        ->url(fn (): string => ManageStaffRoles::getUrl()),
                    Action::make('createRole')->label(__('feedback.staff_role_create'))->icon('heroicon-o-plus')
                        ->authorize(fn (): bool => auth()->user()->can('users.manage'))
                        ->url(fn (): string => ManageStaffRoles::getUrl(['create' => 1])),
                ])->label(__('feedback.staff_role_menu'))->icon('heroicon-o-ellipsis-vertical')->iconButton()
                    ->color('gray')->dropdownPlacement('bottom-end')
                    ->extraAttributes(['class' => 'eg-staff-role-menu']),
            ])->recordActions([
                Action::make('editStaff')->label(__('feedback.edit_question'))->icon('heroicon-o-pencil-square')
                    ->authorize(fn (): bool => auth()->user()->can('users.manage'))
                    ->modalHeading(__('feedback.staff_edit'))->modalSubmitActionLabel(__('feedback.other_question_save'))
                    ->modalCancelActionLabel(__('feedback.other_question_cancel'))
                    ->fillForm(fn (User $record): array => [
                        'name' => $record->name, 'email' => $record->email,
                        'role' => $record->staffRole(), 'active' => $record->active,
                    ])
                    ->schema(static::fields(creating: false))
                    ->action(function (Action $action, User $record, array $data): void {
                        static::saveStaff($action, $data, $record);
                    })
                    ->successNotificationTitle(__('feedback.staff_saved')),
            ]);
    }

    private static function saveStaff(Action $action, array $data, ?User $record = null): void
    {
        try {
            app(StaffUsers::class)->save(auth()->user(), $data, $record);
        } catch (ValidationException $exception) {
            $livewire = $action->getLivewire();
            $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $errors[$path.'.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }

        $action->success();
    }

    private static function fields(bool $creating): array
    {
        return [
            TextInput::make('name')->label(__('feedback.staff_name'))->required()->maxLength(255),
            TextInput::make('email')->label(__('feedback.staff_email'))->email()->required()->maxLength(255),
            Select::make('role')->label(__('feedback.staff_role'))->placeholder(__('feedback.staff_choose_role'))
                ->options(fn (): array => StaffRoles::options())->required()->live()
                ->helperText(fn (Get $get): string => StaffRoles::description($get('role'))),
            Toggle::make('active')->label(__('feedback.staff_active'))->default(true)->required(),
            TextInput::make('password')->label(__('feedback.staff_password'))->password()->revealable()
                ->required($creating)->minLength(8)->maxLength(72)
                ->helperText($creating ? null : __('feedback.staff_password_optional'))
                ->dehydrated(fn (?string $state): bool => filled($state)),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListUsers::route('/')];
    }
}
