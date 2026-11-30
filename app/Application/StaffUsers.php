<?php

namespace App\Application;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class StaffUsers
{
    public function save(User $actor, array $data, ?User $record = null): User
    {
        Access::check($actor, 'users.manage');

        return DB::transaction(function () use ($actor, $data, $record): User {
            Idempotency::lockActor('__staff_management__');
            $actor = User::lockForUpdate()->findOrFail($actor->id);
            Access::check($actor, 'users.manage');
            $user = $record ? User::lockForUpdate()->findOrFail($record->id) : new User;
            $wasAdministrator = $user->exists && $user->can('users.manage');
            $before = ['role' => $user->staffRole(), 'active' => (bool) $user->active];
            $validated = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->getKey())],
                'role' => ['required', 'string', Rule::in(array_keys(StaffRoles::options()))],
                'active' => ['required', 'boolean'],
                'password' => ['bail', $user->exists ? 'nullable' : 'required', 'string', Password::defaults(),
                    function (string $attribute, string $value, Closure $fail): void {
                        if (strlen($value) > 72) {
                            $fail(__('feedback.staff_password_too_long'));
                        }
                    },
                ],
            ])->validate();
            $passwordChanged = filled($validated['password'] ?? null);
            if (! $passwordChanged) {
                unset($validated['password']);
            }
            $user->fill($validated);
            $user->permissions = [];

            if ($wasAdministrator && ! $user->can('users.manage') && ! User::where('active', true)
                ->whereKeyNot($user->getKey())->get()->contains(fn (User $other): bool => $other->can('users.manage'))) {
                throw ValidationException::withMessages(['role' => __('feedback.staff_last_admin')]);
            }

            if ($passwordChanged) {
                $user->remember_token = null;
            }
            $user->save();
            Audit::record((string) $actor->id, $record ? 'staff.user.updated' : 'staff.user.created', 'user', (string) $user->id, [
                'before' => $record ? $before : null,
                'after' => ['role' => $user->role, 'active' => $user->active],
                'password_changed' => $passwordChanged,
            ]);

            return $user;
        }, 5);
    }
}
