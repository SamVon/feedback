<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Models\FeedbackResponse;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardCustomerTotalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config(['feedback.staff_auth' => 'local', 'feedback.customer_total_enabled' => true, 'feedback.customer_jwt_secret' => 'server-only-secret', 'feedback.customer_sync' => [
            'environment' => 'staging', 'user_environment' => 'staging',
            'user_url' => 'https://user.test', 'user_token' => '',
        ]]);
        $this->actingAs(User::factory()->create(['active' => true, 'permissions' => ['analytics.read']]));
    }

    public function test_dashboard_shows_customer_total_without_identity_permission_and_keeps_it_independent_of_feedback_filters(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'total' => 200000,
            'data' => [['id' => 'private-id', 'role' => 'CUSTOMER', 'phone' => 'private-phone', 'first_name' => 'Private Name']],
        ])]);
        $page = Livewire::test(Dashboard::class)->assertSuccessful()
            ->assertSee(__('feedback.customer_total_title'))->assertSee('200,000')
            ->assertSee(__('feedback.customer_total_hint'))->assertSee(now('Asia/Vientiane')->format('d/m/Y H:i'))
            ->assertDontSee('server-only-secret')->assertDontSee('private-id')->assertDontSee('private-phone')->assertDontSee('Private Name');
        $page->set('filters', ['from' => '2026-01-01 00:00:00', 'until' => '2026-01-02 23:59:00', 'source' => 'always_on'])
            ->assertSee('200,000');
        $this->assertSame(0, $page->instance()->summary()['response_count']);
        $this->assertSame(200000, $page->instance()->customerTotal()['total']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('cohort_snapshots', 0);
        $this->assertDatabaseCount('cohort_members', 0);
    }

    public function test_participation_counts_each_customer_once_across_dates_surveys_and_sources_and_refreshes_after_new_feedback(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'total' => 200000, 'data' => []])]);
        $this->recordResponses(['customer-a', 'customer-a', 'customer-b']);
        $this->recordResponses(['customer-a'], source: 'auto_prompt');
        $this->recordResponses(['demo-only'], caller: 'demo');
        $this->recordResponses(['']);

        $page = Livewire::test(Dashboard::class)->assertSuccessful()
            ->assertSee(__('feedback.customer_answered_title'))
            ->assertSee(__('feedback.customer_unanswered_title'))
            ->assertSee('199,998');
        $this->assertSame(2, $page->instance()->customerTotal()['answered']);
        $this->assertSame(199998, $page->instance()->customerTotal()['unanswered']);

        $page->set('filters', ['from' => '2020-01-01', 'until' => '2020-01-02', 'source' => 'always_on']);
        $this->assertSame(0, $page->instance()->summary()['response_count']);
        $this->assertSame(2, $page->instance()->customerTotal()['answered']);

        $this->recordResponses(['customer-c']);
        $page->call('$refresh')->assertSee('199,997');
        $this->assertSame(3, $page->instance()->customerTotal()['answered']);
        Http::assertSentCount(1);
    }

    public function test_participation_displays_zero_when_there_are_no_customers_or_responses(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'total' => 0, 'data' => []])]);
        $page = Livewire::test(Dashboard::class)->assertSuccessful();
        $this->assertSame(0, $page->instance()->customerTotal()['answered']);
        $this->assertSame(0, $page->instance()->customerTotal()['unanswered']);
    }

    public function test_participation_marks_inconsistent_totals_instead_of_displaying_a_negative_estimate(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'total' => 1, 'data' => []])]);
        $this->recordResponses(['customer-a', 'customer-b']);
        $page = Livewire::test(Dashboard::class)->assertSuccessful()
            ->assertSee(__('feedback.customer_participation_mismatch'));
        $this->assertSame(2, $page->instance()->customerTotal()['answered']);
        $this->assertNull($page->instance()->customerTotal()['unanswered']);
    }

    public function test_dashboard_remains_available_when_upstream_is_down_and_clearly_labels_a_stale_total(): void
    {
        Http::fakeSequence()->push(['error' => false, 'total' => 200000, 'data' => []])->pushStatus(401);
        Livewire::test(Dashboard::class)->assertSee('200,000');
        $this->travel(5)->minutes();
        Livewire::test(Dashboard::class)->assertSuccessful()->assertSee('200,000')
            ->assertSee(__('feedback.customer_total_status.stale'));
    }

    public function test_dashboard_shows_unavailable_instead_of_an_invented_zero_when_no_total_has_been_retrieved(): void
    {
        Http::fake(['*' => Http::response([], 403)]);
        $this->recordResponses(['customer-a']);
        $page = Livewire::test(Dashboard::class)->assertSuccessful()
            ->assertSee(__('feedback.customer_total_title'))->assertSee(__('feedback.customer_total_status.unavailable'));
        $this->assertNull($page->instance()->customerTotal()['total']);
        $this->assertSame(1, $page->instance()->customerTotal()['answered']);
        $this->assertNull($page->instance()->customerTotal()['unanswered']);
    }

    public function test_dashboard_rejects_staff_without_analytics_permission_before_contacting_user_service(): void
    {
        $this->actingAs(User::factory()->create(['active' => true, 'permissions' => ['customers.read']]));
        $this->get(Dashboard::getUrl())->assertForbidden();
        Http::assertNothingSent();
    }

    private function recordResponses(array $actors, string $caller = 'app-backend', string $source = 'always_on'): void
    {
        $survey = Survey::create(['code' => (string) Str::uuid(), 'name' => 'Customer participation']);
        $version = $survey->versions()->create(['version' => 1]);
        foreach ($actors as $actor) {
            FeedbackResponse::create([
                'caller' => $caller, 'actor_user_id' => $actor, 'client_submission_id' => (string) Str::uuid(),
                'payload_hash' => str_repeat('a', 64), 'survey_version_id' => $version->id, 'source' => $source,
                'submitted_at' => now()->subMonths(2), 'received_at' => now()->subMonths(2),
            ]);
        }
    }
}
