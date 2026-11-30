<?php

namespace App\Application;

use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StaffRoles
{
    private ?array $definitions = null;

    private const GROUPS = [
        'dashboard' => ['analytics.read'],
        'export' => ['report.export'],
        'report' => ['feedback.read', 'customers.read', 'customer_identity.read'],
        'setting' => ['survey.read', 'survey.edit', 'rules.read', 'rules.edit'],
        'approval' => ['changes.read', 'changes.approve', 'changes.publish'],
    ];

    private const ROLE_GROUPS = [
        'marketing_manager' => ['dashboard', 'export', 'report', 'setting', 'approval'],
        'marketing_data_analyst' => ['dashboard', 'export', 'report', 'setting', 'approval'],
        'marketing' => ['dashboard', 'export', 'report'],
        'released_officer' => ['dashboard'],
        'head_of_business_development' => ['dashboard', 'export', 'report'],
        'business_development' => ['dashboard', 'export', 'report'],
        'cfo' => ['dashboard', 'export', 'report'],
        'cmo' => ['dashboard', 'export', 'report', 'setting', 'approval'],
        'ceo' => ['dashboard', 'export', 'report', 'setting', 'approval'],
    ];

    /** Accounts with the complete pre-role permission set retain administrator access. */
    private const LEGACY_ADMIN_PERMISSIONS = [
        'analytics.read', 'feedback.read', 'customers.read', 'customer_identity.read', 'report.export',
        'survey.read', 'survey.edit', 'rules.read', 'rules.edit', 'changes.read', 'changes.approve',
        'changes.publish', 'audit.read',
    ];

    /** @return array<string, string> */
    private static function defaultLabels(): array
    {
        return [
            'super_admin' => 'Super Admin',
            'marketing_manager' => 'Marketing Manager',
            'marketing_data_analyst' => 'Marketing Data analyst',
            'marketing' => 'Marketing',
            'released_officer' => 'Released Officer',
            'head_of_business_development' => 'Head Of Business Development',
            'business_development' => 'Business Development',
            'cfo' => 'CFO', 'cmo' => 'CMO', 'ceo' => 'CEO',
        ];
    }

    /** @return array<string, array{name: string, permissions: list<string>}> */
    public static function defaults(): array
    {
        $labels = self::defaultLabels();

        return collect(self::ROLE_GROUPS)->map(fn (array $groups, string $code): array => [
            'name' => $labels[$code],
            'permissions' => collect($groups)->flatMap(fn (string $group): array => self::GROUPS[$group])->unique()->values()->all(),
        ])->all();
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return ['super_admin' => 'Super Admin'] + self::editableOptions();
    }

    /** @return array<string, string> */
    public static function editableOptions(): array
    {
        return array_map(fn (array $definition): string => $definition['name'], app(self::class)->definitions());
    }

    public function definitions(): array
    {
        return $this->definitions ??= StaffRole::orderBy('name')->get()
            ->mapWithKeys(fn (StaffRole $role): array => [$role->code => $role->only('name', 'permissions', 'revision')])->all();
    }

    public static function permissionGroups(): array
    {
        return self::GROUPS;
    }

    /** @return list<string> */
    private static function editablePermissions(): array
    {
        return collect(self::GROUPS)->flatten()->unique()->values()->all();
    }

    /** @return list<string> */
    public static function permissions(string $role): array
    {
        if ($role === 'super_admin') {
            return config('feedback.permissions');
        }

        $permissions = app(self::class)->definitions()[$role]['permissions'] ?? [];

        return array_values(array_intersect(self::editablePermissions(), $permissions));
    }

    public static function isLegacySuperAdmin(array $permissions): bool
    {
        return array_diff(self::LEGACY_ADMIN_PERMISSIONS, $permissions) === [];
    }

    public static function description(?string $role): string
    {
        $groups = $role === 'super_admin'
            ? ['dashboard', 'export', 'report', 'setting', 'approval', 'audit', 'users']
            : array_keys(array_filter(self::GROUPS, fn (array $permissions): bool => array_intersect($permissions, self::permissions($role ?? '')) !== []));

        return collect($groups)->map(fn (string $group): string => __('feedback.staff_capabilities.'.$group))->implode(' · ');
    }

    public function save(User $actor, array $data, ?string $code = null): StaffRole
    {
        Access::check($actor, 'users.manage');
        abort_if($code === 'super_admin', 403);

        return DB::transaction(function () use ($actor, $data, $code): StaffRole {
            Idempotency::lockActor('__staff_management__');
            Access::check(User::lockForUpdate()->findOrFail($actor->id), 'users.manage');
            $role = $code ? StaffRole::lockForUpdate()->findOrFail($code) : new StaffRole;
            if (is_string($data['name'] ?? null)) {
                $data['name'] = trim($data['name']);
            }
            $validated = Validator::make($data, [
                'name' => ['required', 'string', 'max:255', Rule::unique('staff_roles', 'name')->ignore($code, 'code')],
                'permissions' => ['present', 'array'],
                'permissions.*' => ['required', 'string', 'distinct', Rule::in(self::editablePermissions())],
                'revision' => [$code ? 'required' : 'nullable', 'integer', 'min:1'],
            ])->validate();
            if (Str::lower($validated['name']) === 'super admin') {
                throw ValidationException::withMessages(['name' => __('feedback.staff_role_reserved')]);
            }
            if ($code && $role->revision !== (int) $validated['revision']) {
                throw ValidationException::withMessages(['role_code' => __('feedback.staff_role_stale')]);
            }

            $before = $role->exists ? $role->only('name', 'permissions', 'revision') : null;
            $role->fill([
                'code' => $code ?? 'role_'.strtolower((string) Str::ulid()),
                'name' => $validated['name'],
                'permissions' => array_values($validated['permissions']),
                'revision' => ($role->revision ?? 0) + 1,
            ])->save();
            Audit::record((string) $actor->id, $code ? 'staff.role.updated' : 'staff.role.created', 'staff_role', $role->code, [
                'before' => $before, 'after' => $role->only('name', 'permissions', 'revision'),
            ]);
            $this->definitions = null;

            return $role;
        }, 5);
    }
}
