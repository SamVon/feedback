<?php

namespace Tests\Feature;

use App\Application\StaffUsers;
use App\Filament\Pages\Customers;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FeedbackReports;
use App\Filament\Pages\Reports;
use App\Filament\Pages\Settings;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\FeedbackResource;
use App\Filament\Resources\Pages\ListUsers;
use App\Filament\Resources\RuleResource;
use App\Filament\Resources\UserResource;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['feedback.staff_auth' => 'local', 'feedback.customer_total_enabled' => false]);
        $this->withSession(['feedback_locale' => 'en']);
    }

    #[DataProvider('roleMatrix')]
    public function test_role_matrix_controls_permissions_and_direct_page_access(string $role, bool $report, bool $setting, bool $administrator): void
    {
        $user = User::factory()->create(['active' => true, 'role' => $role, 'permissions' => config('feedback.permissions')]);
        $this->assertTrue($user->can('analytics.read'));
        foreach (['feedback.read', 'customers.read', 'customer_identity.read', 'report.export'] as $permission) {
            $this->assertSame($report, $user->can($permission), $permission);
        }
        foreach (['survey.read', 'survey.edit', 'rules.read', 'rules.edit', 'changes.read', 'changes.approve', 'changes.publish'] as $permission) {
            $this->assertSame($setting, $user->can($permission), $permission);
        }
        $this->assertSame($administrator, $user->can('users.manage'));
        $this->assertSame($administrator, $user->can('audit.read'));

        $this->actingAs($user)->get(Dashboard::getUrl())->assertOk();
        $this->get(Customers::getUrl())->assertStatus($report ? 200 : 403);
        $this->get(FeedbackReports::getUrl())->assertStatus($report ? 200 : 403);
        $this->get(FeedbackResource::getUrl())->assertStatus($report ? 200 : 403);
        $this->get(Reports::getUrl())->assertStatus($report ? 200 : 403);
        $this->get(RuleResource::getUrl())->assertStatus($setting ? 200 : 403);
        $this->get(UserResource::getUrl())->assertStatus($administrator ? 200 : 403);
        $this->get(AuditResource::getUrl())->assertStatus($administrator ? 200 : 403);
        if ($setting) {
            $page = $this->get(Settings::getUrl())->assertOk();
            if ($administrator) {
                $page->assertSee(__('feedback.staff_users'))->assertSee(__('feedback.audit'));
            } else {
                $page->assertDontSee(__('feedback.staff_users'))->assertDontSee(__('feedback.audit'));
            }
        }
    }

    public static function roleMatrix(): array
    {
        return [
            ['marketing_manager', true, true, false],
            ['marketing_data_analyst', true, true, false],
            ['marketing', true, false, false],
            ['released_officer', false, false, false],
            ['head_of_business_development', true, false, false],
            ['business_development', true, false, false],
            ['cfo', true, false, false],
            ['cmo', true, true, false],
            ['ceo', true, true, false],
            ['super_admin', true, true, true],
        ];
    }

    public function test_super_admin_can_create_and_reassign_staff_in_filament_with_audit_records_and_optional_password(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin', 'permissions' => []]);
        $this->actingAs($admin);
        $password = 'Staff-password-2026';
        $page = Livewire::test(ListUsers::class)->callTableAction('createStaff', data: [
            'name' => 'Marketing user', 'email' => 'marketing@example.test',
            'role' => 'marketing', 'active' => true, 'password' => $password,
        ])->assertHasNoTableActionErrors();
        $staff = User::where('email', 'marketing@example.test')->firstOrFail();
        $this->assertTrue(Hash::check($password, $staff->password));
        $this->assertSame('marketing', $staff->role);
        $this->assertSame([], $staff->permissions);
        $this->assertTrue($staff->can('report.export'));
        $hash = $staff->password;

        $page->callTableAction('editStaff', $staff, data: [
            'name' => $staff->name, 'email' => $staff->email,
            'role' => 'released_officer', 'active' => true, 'password' => '',
        ])->assertHasNoTableActionErrors();
        $staff->refresh();
        $this->assertSame($hash, $staff->password);
        $this->assertFalse($staff->can('report.export'));
        $this->assertTrue($staff->can('analytics.read'));
        $this->assertDatabaseCount('audit_events', 2);
        $change = AuditEvent::where('operation', 'staff.user.updated')->firstOrFail();
        $this->assertSame((string) $admin->id, $change->actor);
        $this->assertSame('marketing', $change->details['before']['role']);
        $this->assertSame('released_officer', $change->details['after']['role']);
        $this->assertFalse($change->details['password_changed']);
        $this->assertStringNotContainsString($password, AuditEvent::all()->toJson());
        $this->assertStringNotContainsString($hash, AuditEvent::all()->toJson());
    }

    public function test_role_assignment_ignores_injected_individual_permissions_and_disabling_staff_revokes_access(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $data = ['name' => 'Officer', 'email' => 'officer@example.test', 'role' => 'released_officer',
            'active' => true, 'password' => 'Staff-password-2026', 'permissions' => config('feedback.permissions')];
        $staff = app(StaffUsers::class)->save($admin, $data);
        $this->assertFalse($staff->can('users.manage'));
        $this->assertSame([], $staff->permissions);
        app(StaffUsers::class)->save($admin, array_replace($data, ['active' => false, 'password' => '']), $staff);
        $this->assertFalse($staff->fresh()->can('analytics.read'));
    }

    public function test_filament_shows_duplicate_email_and_last_administrator_validation_errors(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->callTableAction('createStaff', data: [
            'name' => 'Duplicate account', 'email' => $admin->email, 'role' => 'marketing',
            'active' => true, 'password' => 'Staff-password-2026',
        ])->assertHasTableActionErrors(['email']);

        Livewire::test(ListUsers::class)->callTableAction('editStaff', $admin, data: [
            'name' => $admin->name, 'email' => $admin->email, 'role' => 'marketing', 'active' => true,
        ])->assertHasTableActionErrors(['role']);
        $this->assertSame('super_admin', $admin->fresh()->role);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_non_admin_and_stale_admin_identity_cannot_change_staff_permissions(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $staleAdmin = $admin->fresh();
        $admin->update(['role' => 'ceo']);
        $this->actingAs($admin);
        Livewire::test(ListUsers::class)->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(StaffUsers::class)->save($staleAdmin, [
            'name' => 'Forbidden', 'email' => 'forbidden@example.test', 'role' => 'super_admin',
            'active' => true, 'password' => 'Staff-password-2026',
        ]);
    }

    public function test_last_active_super_admin_is_preserved_and_another_admin_allows_downgrade(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $data = ['name' => $admin->name, 'email' => $admin->email, 'role' => 'marketing', 'active' => false];
        try {
            app(StaffUsers::class)->save($admin, $data, $admin);
            $this->fail('The last administrator was removed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role', $exception->errors());
        }
        $this->assertSame('super_admin', $admin->fresh()->role);
        $this->assertTrue($admin->fresh()->active);
        $this->assertDatabaseCount('audit_events', 0);

        User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $changed = app(StaffUsers::class)->save($admin, $data, $admin);
        $this->assertFalse($changed->can('users.manage'));
        $this->assertFalse($changed->active);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_existing_full_permission_administrators_and_individual_permissions_are_supported(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => null,
            'permissions' => array_values(array_diff(config('feedback.permissions'), ['users.manage']))]);
        $this->assertSame('super_admin', $admin->staffRole());
        $this->assertTrue($admin->can('users.manage'));
        $this->assertTrue($admin->can('audit.read'));

        $viewer = User::factory()->create(['active' => true, 'role' => null,
            'permissions' => ['analytics.read', 'feedback.read', 'audit.read', 'users.manage']]);
        $this->assertTrue($viewer->can('feedback.read'));
        $this->assertFalse($viewer->can('audit.read'));
        $this->assertFalse($viewer->can('users.manage'));
        $viewer->update(['role' => 'unknown-role']);
        $this->assertFalse($viewer->can('analytics.read'));
    }

    public function test_unknown_roles_and_duplicate_emails_fail_without_creating_accounts_or_audit_records(): void
    {
        $admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $data = ['name' => 'Invalid', 'email' => 'new@example.test', 'role' => 'unknown-role',
            'active' => true, 'password' => 'Staff-password-2026'];
        foreach ([
            $data,
            array_replace($data, ['role' => 'marketing', 'email' => $admin->email]),
            array_replace($data, ['role' => 'marketing', 'password' => str_repeat('ກ', 30)]),
        ] as $invalid) {
            try {
                app(StaffUsers::class)->save($admin, $invalid);
                $this->fail('Invalid staff account was created.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_events', 0);
    }
}
