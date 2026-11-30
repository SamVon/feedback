<?php

namespace Tests\Feature;

use App\Application\StaffRoles;
use App\Application\StaffUsers;
use App\Filament\Pages\ManageStaffRoles;
use App\Filament\Pages\Settings;
use App\Filament\Resources\UserResource;
use App\Models\AuditEvent;
use App\Models\StaffRole;
use App\Models\User;
use Database\Seeders\StaffRoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StaffRoleEditorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['feedback.staff_auth' => 'local', 'feedback.customer_total_enabled' => false]);
        $this->withSession(['feedback_locale' => 'en']);
        $this->admin = User::factory()->create(['active' => true, 'role' => 'super_admin']);
        $this->actingAs($this->admin);
    }

    public function test_users_have_separate_navigation_and_role_actions_next_to_add_staff(): void
    {
        $this->get(UserResource::getUrl())->assertOk()->assertSee(__('feedback.staff_create'))
            ->assertSee(__('feedback.staff_role_edit'))->assertSee(__('feedback.staff_role_create'))
            ->assertSee(ManageStaffRoles::getUrl(), false)->assertSee(ManageStaffRoles::getUrl(['create' => 1]), false);
        $html = $this->get(Settings::getUrl())->assertOk()->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new \DOMXPath($document);
        $this->assertCount(0, $xpath->query('//section[contains(@class,"eg-settings-panel")]//a[@href="'.UserResource::getUrl().'"]'));
        $this->assertCount(1, $xpath->query('//a[contains(@class,"fi-sidebar-item-btn")][@href="'.UserResource::getUrl().'"]'));
        $rolePage = $this->get(ManageStaffRoles::getUrl())->assertOk()->getContent();
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$rolePage);
        $selected = (new \DOMXPath($document))->query('//li[contains(concat(" ",normalize-space(@class)," ")," fi-active ")]/a[contains(@class,"fi-sidebar-item-btn")]');
        $this->assertCount(1, $selected);
        $this->assertSame(UserResource::getUrl(), $selected[0]->getAttribute('href'));
    }

    public function test_new_role_can_be_created_in_the_page_and_assigned_to_staff(): void
    {
        $page = Livewire::withQueryParams(['create' => 1])->test(ManageStaffRoles::class)
            ->fillForm(['name' => 'Support observer', 'permission_groups' => [
                'dashboard' => ['analytics.read'], 'report' => ['feedback.read'],
                'export' => [], 'setting' => [], 'approval' => [],
            ]])->call('save')->assertHasNoFormErrors();
        $role = StaffRole::where('name', 'Support observer')->firstOrFail();
        $page->assertRedirect(ManageStaffRoles::getUrl(['role' => $role->code]));
        $this->assertSame(1, $role->revision);
        $this->assertSame('Support observer', StaffRoles::options()[$role->code]);
        $member = app(StaffUsers::class)->save($this->admin, [
            'name' => 'Observer', 'email' => 'observer@example.test', 'role' => $role->code,
            'active' => true, 'password' => 'Staff-password-2026',
        ]);
        $this->assertTrue($member->can('analytics.read'));
        $this->assertTrue($member->can('feedback.read'));
        $this->assertFalse($member->can('report.export'));
        $this->assertFalse($member->can('users.manage'));
        $this->assertDatabaseHas('audit_events', ['operation' => 'staff.role.created', 'entity_id' => $role->code]);
    }

    public function test_editing_permissions_updates_existing_members_and_records_before_and_after(): void
    {
        $member = User::factory()->create(['active' => true, 'role' => 'marketing']);
        $this->assertTrue($member->can('report.export'));
        Livewire::withQueryParams(['role' => 'marketing'])->test(ManageStaffRoles::class)
            ->assertSet('data.permission_groups.export', ['report.export'])
            ->set('data.permission_groups.export', [])->call('save')->assertHasNoFormErrors()
            ->assertSet('data.revision', 2);
        $this->assertFalse($member->can('report.export'));
        $this->assertTrue($member->can('feedback.read'));
        $this->assertSame('marketing', $member->fresh()->role);
        $audit = AuditEvent::where('operation', 'staff.role.updated')->firstOrFail();
        $this->assertContains('report.export', $audit->details['before']['permissions']);
        $this->assertNotContains('report.export', $audit->details['after']['permissions']);
    }

    public function test_stale_editor_cannot_overwrite_another_administrators_changes(): void
    {
        $first = Livewire::withQueryParams(['role' => 'marketing'])->test(ManageStaffRoles::class);
        $second = Livewire::withQueryParams(['role' => 'marketing'])->test(ManageStaffRoles::class);
        $first->set('data.name', 'Marketing team')->call('save')->assertHasNoFormErrors();
        $second->set('data.name', 'Outdated name')->call('save')->assertHasFormErrors(['role_code']);
        $this->assertSame('Marketing team', StaffRole::findOrFail('marketing')->name);
        $this->assertDatabaseCount('audit_events', 1);
    }

    public function test_private_permissions_and_reserved_role_names_are_rejected(): void
    {
        foreach ([
            ['name' => 'Private role', 'permissions' => ['users.manage']],
            ['name' => 'Private audit role', 'permissions' => ['audit.read']],
            ['name' => ' Super Admin ', 'permissions' => []],
            ['name' => ' marketing ', 'permissions' => []],
        ] as $data) {
            try {
                app(StaffRoles::class)->save($this->admin, $data);
                $this->fail('Invalid role was created.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $this->assertDatabaseCount('staff_roles', 9);
        $this->assertDatabaseCount('audit_events', 0);
        $corrupt = StaffRole::factory()->create(['permissions' => ['users.manage', 'audit.read', 'analytics.read']]);
        $member = User::factory()->create(['active' => true, 'role' => $corrupt->code]);
        $this->assertFalse($member->can('users.manage'));
        $this->assertFalse($member->can('audit.read'));
    }

    public function test_super_admin_definition_is_protected_and_seed_retries_preserve_custom_permissions(): void
    {
        try {
            app(StaffRoles::class)->save($this->admin, ['name' => 'Changed', 'permissions' => []], 'super_admin');
            $this->fail('System administrator role was changed.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        app(StaffRoles::class)->save($this->admin, ['name' => 'Marketing', 'permissions' => [], 'revision' => 1], 'marketing');
        $this->seed(StaffRoleSeeder::class);
        $this->assertSame([], StaffRole::findOrFail('marketing')->permissions);
        $this->assertSame(2, StaffRole::findOrFail('marketing')->revision);
        $this->assertDatabaseCount('staff_roles', 9);
    }

    public function test_non_admin_cannot_open_or_save_role_permissions(): void
    {
        $viewer = User::factory()->create(['active' => true, 'role' => 'ceo']);
        $this->actingAs($viewer)->get(ManageStaffRoles::getUrl())->assertForbidden();
        Livewire::test(ManageStaffRoles::class)->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(StaffRoles::class)->save($viewer, ['name' => 'Forbidden', 'permissions' => []]);
    }
}
