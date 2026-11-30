<?php

namespace Tests\Feature;

use App\Application\Changes;
use App\Application\Idempotency;
use App\Application\PopupPolicy;
use App\Filament\Resources\Pages\ListRules;
use App\Models\FeedbackAnswer;
use App\Models\RuleVersion;
use App\Models\SurveyVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PopupPolicyTest extends TestCase
{
    use RefreshDatabase;

    private SurveyVersion $survey;

    private User $staff;

    private function prepare(): void
    {
        $this->travelTo(Carbon::parse('2026-01-01T12:00:00Z'));
        config(['feedback.staff_auth' => 'local', 'feedback.services.app-backend.token_hash' => hash('sha256', 'popup-test')]);
        $this->staff = User::factory()->create(['active' => true, 'permissions' => config('feedback.permissions')]);
        $changes = app(Changes::class);
        $this->survey = $changes->surveyDraft($this->staff, ['code' => 'popup-test', 'name' => 'Popup test', 'questions' => [
            ['code' => 'overall', 'type' => 'rating', 'label' => ['en' => 'Overall', 'lo' => 'ຄະແນນ'], 'required' => true, 'max_length' => 100, 'max_choices' => 1, 'options' => []],
        ]]);
        $rule = $changes->ruleDraft($this->staff, $this->rules());
        foreach ([['survey', $this->survey], ['rules', $rule]] as [$type, $version]) {
            foreach (['submit', 'approve', 'publish'] as $action) {
                $changes->transition($this->staff, $type, $version->id, 1, $action);
            }
        }
    }

    private function rules(): array
    {
        return ['channels' => ['auto_prompt' => true, 'always_on' => true], 'transaction_rules' => [
            ['transaction_type' => 'BUY_GOLD', 'enabled' => true, 'max_responses' => 3, 'cooldown_days' => 30, 'reset_policy' => 'pending_confirmation'],
            ['transaction_type' => 'SALE_GOLD', 'enabled' => true, 'max_responses' => 3, 'cooldown_days' => 30, 'reset_policy' => 'pending_confirmation'],
        ], 'rate_limit' => 5, 'rate_window_seconds' => 3600, 'invitation_ttl_seconds' => 86400];
    }

    private function apiPost(string $path, array $data, string $key): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer popup-test', 'X-Service-ID' => 'app-backend', 'Idempotency-Key' => $key])
            ->postJson('/internal/v1/feedback/'.$path, $data);
    }

    private function context(string $type, string $transaction, string $actor = 'actor-1'): array
    {
        return ['actor_user_id' => $actor, 'survey_version_id' => $this->survey->id, 'transaction_context' => [
            'transaction_id' => $transaction, 'transaction_type' => $type, 'transaction_occurred_at' => now()->subMinute()->format('Y-m-d\TH:i:s\Z'),
            'verified_at' => now()->format('Y-m-d\TH:i:s\Z'), 'success_verified' => true,
        ]];
    }

    private function eligibility(string $type, string $transaction, string $actor = 'actor-1'): TestResponse
    {
        return $this->apiPost('eligibility', $this->context($type, $transaction, $actor), 'eligibility-'.$transaction);
    }

    private function response(string $invitation, string $submission = 'submission-1'): array
    {
        return ['actor_user_id' => 'actor-1', 'client_submission_id' => $submission, 'survey_version_id' => $this->survey->id,
            'source' => 'auto_prompt', 'invitation_id' => $invitation, 'submitted_at' => now()->format('Y-m-d\TH:i:s\Z'),
            'answers' => [['question_id' => $this->survey->questions()->first()->id, 'rating_value' => 5]]];
    }

    public function test_unlimited_test_switch_preserves_disabled_triggers_schedules_and_production_limits(): void
    {
        $this->prepare();
        config(['feedback.test_unlimited_popup' => true]);
        $invitation = $this->eligibility('BUY_GOLD', 'test-buy')->assertCreated()->json('invitation_id');
        $this->apiPost('responses', $this->response($invitation), 'test-buy-answer')->assertCreated();
        $rules = $this->rules();
        $policy = app(PopupPolicy::class);
        $rules['transaction_rules'][0]['enabled'] = false;
        $this->assertSame('trigger_disabled', $policy->state('actor-1', 'BUY_GOLD', $rules)['reason']);
        $rules = $this->rules();
        $rules['channels']['auto_prompt'] = false;
        $this->assertSame('trigger_disabled', $policy->state('actor-1', 'BUY_GOLD', $rules)['reason']);
        $rules = $this->rules();
        $rules['popup_schedule'] = ['starts_at' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z'), 'ends_at' => null];
        $this->assertSame('outside_schedule', $policy->state('actor-1', 'BUY_GOLD', $rules)['reason']);

        $this->app->instance('env', 'production');
        $state = $policy->state('actor-1', 'BUY_GOLD', $this->rules());
        $this->assertFalse($state['eligible']);
        $this->assertTrue($state['limits_enforced']);
        $this->assertSame('cooldown_active', $state['reason']);
        $this->assertSame(3, $state['max_responses']);
        $this->assertSame(30, $state['cooldown_days']);
    }

    public function test_stored_buy_response_starts_30_days_only_for_that_account_and_type(): void
    {
        $this->prepare();
        $invitation = $this->eligibility('BUY_GOLD', 'buy-1')->assertCreated()->json('invitation_id');
        $this->travel(1)->hour();
        $this->apiPost('responses', $this->response($invitation), 'submit')->assertCreated();

        $this->eligibility('BUY_GOLD', 'buy-2')->assertOk()->assertJsonPath('eligible', false)
            ->assertJsonPath('reason', 'cooldown_active')->assertJsonPath('successful_response_count', 1)
            ->assertJsonPath('cooldown_until', '2026-01-31T13:00:00Z');
        $sale = $this->eligibility('SALE_GOLD', 'sale-1')->assertCreated()->assertJsonPath('successful_response_count', 0)->json('invitation_id');
        $this->apiPost('responses', $this->response($sale, 'sale-answer'), 'sale-answer')->assertCreated();
        $this->eligibility('SALE_GOLD', 'sale-2')->assertJsonPath('successful_response_count', 1)->assertJsonPath('reason', 'cooldown_active');
        $this->eligibility('BUY_GOLD', 'other-buy', 'actor-2')->assertCreated()->assertJsonPath('successful_response_count', 0);
        $this->assertDatabaseCount('feedback_responses', 2);
    }

    public function test_rules_editor_cooldown_takes_effect_only_after_publishing_and_uses_last_answer_time(): void
    {
        $this->prepare();
        $invitation = $this->eligibility('BUY_GOLD', 'before-edit')->assertCreated()->json('invitation_id');
        $this->apiPost('responses', $this->response($invitation), 'before-edit-answer')->assertCreated();
        $published = RuleVersion::where('status', 'published')->firstOrFail();
        $originalRules = $published->rules;
        $this->actingAs($this->staff);
        Livewire::test(ListRules::class)->callTableAction('newVersion', $published, data: ['popup_cooldown_days' => 7])
            ->assertHasNoTableActionErrors();
        $draft = RuleVersion::where('status', 'draft')->firstOrFail();
        $this->assertSame([7], collect($draft->rules['transaction_rules'])->pluck('cooldown_days')->unique()->values()->all());
        $this->assertSame($originalRules, $published->fresh()->rules);
        $this->eligibility('BUY_GOLD', 'still-old-policy')->assertJsonPath('cooldown_days', 30)
            ->assertJsonPath('cooldown_until', '2026-01-31T12:00:00Z');
        Livewire::test(ListRules::class)->callTableAction('publish', $draft, data: ['revision' => $draft->revision])
            ->assertHasNoTableActionErrors();
        $this->getJson('/internal/v1/feedback/config?survey_code=popup-test')
            ->assertOk()->assertJsonPath('rules.transaction_rules.0.cooldown_days', 7);
        $this->eligibility('BUY_GOLD', 'new-policy')->assertJsonPath('cooldown_days', 7)
            ->assertJsonPath('reason', 'cooldown_active')->assertJsonPath('cooldown_until', '2026-01-08T12:00:00Z');
        Livewire::test(ListRules::class)->mountTableAction('details', $draft->fresh())
            ->assertMountedActionModalSee(__('feedback.rules_days', ['count' => 7]));
        $this->travelTo(Carbon::parse('2026-01-08T11:59:59Z'));
        $this->eligibility('BUY_GOLD', 'seven-days-too-soon')->assertJsonPath('reason', 'cooldown_active');
        $this->travel(1)->second();
        $this->eligibility('BUY_GOLD', 'seven-days-complete')->assertCreated()->assertJsonPath('eligible', true)
            ->assertJsonPath('successful_response_count', 1);
        $this->eligibility('SALE_GOLD', 'sale-independent')->assertCreated()->assertJsonPath('successful_response_count', 0);
    }

    public function test_zero_cooldown_removes_waiting_period_but_preserves_three_answer_limit(): void
    {
        $this->prepare();
        $rules = $this->rules();
        $rules['transaction_rules'][0]['cooldown_days'] = 0;
        $rules['transaction_rules'][1]['cooldown_days'] = 14;
        $version = app(Changes::class)->ruleDraft($this->staff, $rules);
        app(Changes::class)->transition($this->staff, 'rules', $version->id, $version->revision, 'publish');
        $this->withHeaders(['Authorization' => 'Bearer popup-test', 'X-Service-ID' => 'app-backend'])
            ->getJson('/internal/v1/feedback/config?survey_code=popup-test')->assertOk()
            ->assertJsonPath('rules.transaction_rules.0.cooldown_days', 0)
            ->assertJsonPath('rules.transaction_rules.1.cooldown_days', 14);
        for ($index = 1; $index <= 3; $index++) {
            $id = $this->eligibility('BUY_GOLD', 'no-wait-'.$index)->assertCreated()->assertJsonPath('eligible', true)
                ->assertJsonPath('cooldown_days', 0)->assertJsonPath('cooldown_until', null)->json('invitation_id');
            $this->apiPost('responses', $this->response($id, 'no-wait-'.$index), 'answer-no-wait-'.$index)->assertCreated();
        }
        $this->eligibility('BUY_GOLD', 'fourth-no-wait')->assertJsonPath('eligible', false)
            ->assertJsonPath('reason', 'response_limit_reached')->assertJsonPath('successful_response_count', 3);
        $this->eligibility('SALE_GOLD', 'sale-no-buy-limit')->assertCreated()->assertJsonPath('cooldown_days', 14);
    }

    #[TestWith([-1])]
    #[TestWith([366])]
    #[TestWith([1.5])]
    public function test_cooldown_validation_rejects_invalid_values_in_editor_and_service(int|float $days): void
    {
        $this->prepare();
        $this->actingAs($this->staff);
        $published = RuleVersion::firstOrFail();
        Livewire::test(ListRules::class)->callTableAction('newVersion', $published, data: ['popup_cooldown_days' => $days])
            ->assertHasTableActionErrors(['popup_cooldown_days']);
        $this->assertDatabaseCount('rule_versions', 1);
        $rules = $this->rules();
        $rules['transaction_rules'][0]['cooldown_days'] = $days;
        try {
            app(Changes::class)->ruleDraft($this->staff, $rules);
            $this->fail('Invalid cooldown accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('transaction_rules.0.cooldown_days', $exception->errors());
        }
        $this->assertDatabaseCount('rule_versions', 1);
    }

    public function test_new_rule_can_set_cooldown_and_customer_service_edit_preserves_it(): void
    {
        $this->prepare();
        $this->actingAs($this->staff);
        Livewire::test(ListRules::class)->callTableAction('draft', data: ['popup_cooldown_days' => 365])
            ->assertHasNoTableActionErrors();
        $draft = RuleVersion::where('status', 'draft')->firstOrFail();
        $this->assertSame([365], collect($draft->rules['transaction_rules'])->pluck('cooldown_days')->unique()->values()->all());
        $normalized = PopupPolicy::normalizeRules($draft->rules);
        $normalized['customer_service']['enabled'] = false;
        $updated = app(Changes::class)->ruleDraft($this->staff, $normalized, $draft->id, $draft->revision);
        $this->assertSame(365, $updated->rules['transaction_rules'][0]['cooldown_days']);
    }

    public function test_shown_dismissed_and_invalid_answers_do_not_consume_quota(): void
    {
        $this->prepare();
        $invitation = $this->eligibility('BUY_GOLD', 'buy-1')->assertCreated()->json('invitation_id');
        foreach (['shown', 'dismissed'] as $type) {
            $this->apiPost('prompt-events', ['actor_user_id' => 'actor-1', 'invitation_id' => $invitation, 'event_id' => $type, 'event_type' => $type, 'occurred_at' => now()->format('Y-m-d\TH:i:s\Z')], $type)->assertCreated();
        }
        $bad = $this->response($invitation);
        $bad['answers'][0]['rating_value'] = 9;
        $this->apiPost('responses', $bad, 'bad')->assertUnprocessable();

        $this->eligibility('BUY_GOLD', 'buy-2')->assertCreated()->assertJsonPath('successful_response_count', 0)->assertJsonPath('cooldown_until', null);
        $this->assertDatabaseCount('feedback_responses', 0);
        $this->assertDatabaseMissing('idempotency_records', ['operation' => 'responses.create', 'key' => 'bad']);
    }

    public function test_failed_answer_write_rolls_back_receipt_quota_and_cooldown_together(): void
    {
        $this->prepare();
        $invitation = $this->eligibility('BUY_GOLD', 'buy')->assertCreated()->json('invitation_id');
        $payload = $this->response($invitation);
        $failWrite = true;
        FeedbackAnswer::creating(function () use (&$failWrite): void {
            if ($failWrite) {
                throw new \RuntimeException('Simulated answer storage failure after response insert.');
            }
        });
        $this->apiPost('responses', $payload, 'retry-after-failure')->assertStatus(500);
        $this->assertDatabaseCount('feedback_responses', 0);
        $this->assertDatabaseCount('feedback_answers', 0);
        $this->assertDatabaseMissing('idempotency_records', ['operation' => 'responses.create', 'key' => 'retry-after-failure']);
        $this->eligibility('BUY_GOLD', 'after-failure')->assertCreated()->assertJsonPath('successful_response_count', 0)->assertJsonPath('cooldown_until', null);
        $failWrite = false;
        $this->apiPost('responses', $payload, 'retry-after-failure')->assertCreated();
        $this->eligibility('BUY_GOLD', 'after-retry')->assertJsonPath('successful_response_count', 1)->assertJsonPath('cooldown_until', '2026-01-31T12:00:00Z');
        $this->assertDatabaseCount('feedback_answers', 1);
    }

    public function test_retry_does_not_restart_cooldown_and_old_invitation_cannot_bypass_it(): void
    {
        $this->prepare();
        $context = $this->context('BUY_GOLD', 'buy-1');
        $invitation = $this->apiPost('eligibility', $context, 'inv')->assertCreated()->json('invitation_id');
        $other = $this->eligibility('BUY_GOLD', 'buy-2')->assertCreated()->json('invitation_id');
        $payload = $this->response($invitation);
        $first = $this->apiPost('responses', $payload, 'submit')->assertCreated()->json();
        $this->travel(2)->hours();
        $this->apiPost('responses', $payload, 'submit')->assertOk()->assertExactJson($first);
        $this->apiPost('responses', $payload, 'new-key-same-submission')->assertOk()->assertExactJson($first);
        $this->apiPost('responses', $this->response($other, 'another-answer'), 'another-answer')->assertUnprocessable();
        $this->apiPost('eligibility', $context, 'inv')->assertOk()->assertJsonPath('eligible', false)->assertJsonPath('reason', 'cooldown_active')
            ->assertJsonPath('successful_response_count', 1)->assertJsonPath('cooldown_until', '2026-01-31T12:00:00Z');
        $this->assertDatabaseCount('feedback_responses', 1);
    }

    public function test_30_day_boundary_allows_next_response_but_never_resets_three_response_limit(): void
    {
        $this->prepare();
        $invitation = $this->eligibility('BUY_GOLD', 'first')->assertCreated()->json('invitation_id');
        $this->apiPost('responses', $this->response($invitation), 'first')->assertCreated();
        $this->travelTo(Carbon::parse('2026-01-31T11:59:59Z'));
        $denied = $this->context('BUY_GOLD', 'too-soon');
        $this->apiPost('eligibility', $denied, 'too-soon')->assertJsonPath('reason', 'cooldown_active');
        $this->travel(1)->second();
        $this->apiPost('eligibility', $denied, 'too-soon')->assertJsonPath('eligible', false)->assertJsonPath('reason', 'evaluation_retry_requires_new_key')->assertJsonPath('successful_response_count', 1);
        $next = $this->eligibility('BUY_GOLD', 'second')->assertCreated()->assertJsonPath('successful_response_count', 1)->json('invitation_id');
        $this->apiPost('responses', $this->response($next, 'second'), 'second')->assertCreated();
        $this->travel(30)->days();
        $third = $this->eligibility('BUY_GOLD', 'third')->assertCreated()->assertJsonPath('successful_response_count', 2)->json('invitation_id');
        $this->apiPost('responses', $this->response($third, 'third'), 'third')->assertCreated();
        $this->travel(30)->days();
        $this->eligibility('BUY_GOLD', 'fourth')->assertOk()->assertJsonPath('eligible', false)->assertJsonPath('reason', 'response_limit_reached')
            ->assertJsonPath('successful_response_count', 3)->assertJsonPath('remaining_responses', 0)->assertJsonPath('reset_policy', 'pending_confirmation');
        $this->travel(365)->days();
        $newRules = app(Changes::class)->ruleDraft($this->staff, $this->rules());
        foreach (['submit', 'approve', 'publish'] as $action) {
            app(Changes::class)->transition($this->staff, 'rules', $newRules->id, 1, $action);
        }
        $this->eligibility('BUY_GOLD', 'year-later')->assertJsonPath('reason', 'response_limit_reached')->assertJsonPath('successful_response_count', 3);
        $this->eligibility('SALE_GOLD', 'sale')->assertCreated()->assertJsonPath('successful_response_count', 0);
        $this->assertDatabaseCount('feedback_responses', 3);
    }

    public function test_always_on_and_failed_success_verification_do_not_affect_popup_state(): void
    {
        $this->prepare();
        $context = $this->context('BUY_GOLD', 'unverified');
        $context['transaction_context']['success_verified'] = false;
        $this->apiPost('eligibility', $context, 'unverified')->assertUnprocessable();
        $this->assertDatabaseCount('feedback_invitations', 0);
        $payload = $this->response('unused');
        unset($payload['invitation_id']);
        $payload['source'] = 'always_on';
        for ($i = 0; $i < 5; $i++) {
            $payload['client_submission_id'] = 'always-'.$i;
            $this->apiPost('responses', $payload, 'always-'.$i)->assertCreated();
        }
        $invitation = $this->eligibility('BUY_GOLD', 'buy')->assertCreated()->assertJsonPath('successful_response_count', 0)->assertJsonPath('cooldown_until', null)->json('invitation_id');
        $this->apiPost('responses', $this->response($invitation, 'popup'), 'popup')->assertCreated();
        $this->assertDatabaseCount('feedback_responses', 6);
    }

    public function test_legacy_published_rules_use_effective_policy_without_rewriting_history(): void
    {
        $this->prepare();
        $legacy = ['channels' => ['auto_prompt' => true, 'always_on' => true], 'transaction_types' => ['BUY_GOLD', 'SALE_GOLD'], 'cooldown_seconds' => 5, 'rate_limit' => 5, 'rate_window_seconds' => 3600, 'invitation_ttl_seconds' => 86400];
        $version = RuleVersion::create(['version' => 2, 'status' => 'published', 'rules' => $legacy, 'published_at' => now()]);
        $id = $this->eligibility('BUY_GOLD', 'buy')->assertCreated()->json('invitation_id');
        $this->apiPost('responses', $this->response($id), 'submit')->assertCreated();
        $this->travel(6)->seconds();
        $this->eligibility('BUY_GOLD', 'later')->assertJsonPath('reason', 'cooldown_active');
        $this->getJson('/internal/v1/feedback/config?survey_code=popup-test')->assertOk()->assertJsonPath('rules.transaction_rules.0.max_responses', 3)->assertJsonPath('rules.transaction_rules.0.cooldown_days', 30);
        $this->assertSame(Idempotency::hash($legacy), Idempotency::hash($version->fresh()->rules));
    }

    #[TestWith(['WITHDRAW_GOLD'])]
    #[TestWith(['INVESTMENT'])]
    #[TestWith(['AUTO_BUY_SALE_GOLD'])]
    #[TestWith(['GOLDEN_GIFT'])]
    public function test_transaction_can_be_enabled_and_published_without_enabling_other_transactions(string $type): void
    {
        $this->prepare();
        $this->actingAs($this->staff);
        $version = RuleVersion::firstOrFail();
        $originalRules = $version->rules;
        Livewire::test(ListRules::class)->callTableAction('newVersion', $version, data: ['enabled_transaction_types' => [$type]])
            ->assertHasNoTableActionErrors();
        $draft = RuleVersion::where('status', 'draft')->firstOrFail();
        $rules = collect($draft->rules['transaction_rules'])->keyBy('transaction_type');
        $this->assertCount(6, $rules);
        $this->assertTrue($rules[$type]['enabled']);
        $this->assertCount(1, $rules->where('enabled', true));
        $this->assertSame($originalRules, $version->fresh()->rules);
        foreach (['submit', 'approve', 'publish'] as $action) {
            app(Changes::class)->transition($this->staff, 'rules', $draft->id, 1, $action);
        }
        $id = $this->eligibility($type, 'withdraw')->assertCreated()->assertJsonPath('eligible', true)->json('invitation_id');
        $this->apiPost('responses', $this->response($id), 'withdraw-answer')->assertCreated();
        $this->eligibility($type, 'withdraw-next')->assertJsonPath('reason', 'cooldown_active')->assertJsonPath('successful_response_count', 1);
        $this->eligibility('BUY_GOLD', 'buy-disabled')->assertJsonPath('reason', 'trigger_disabled');
    }

    public function test_filament_rules_show_pending_policy_and_save_independent_type_switches(): void
    {
        $this->prepare();
        $this->actingAs($this->staff);
        $version = RuleVersion::firstOrFail();
        $rules = $this->rules();
        $rules['transaction_rules'][1]['enabled'] = false;
        Livewire::test(ListRules::class)->callTableAction('newVersion', $version, data: ['enabled_transaction_types' => ['BUY_GOLD']])
            ->assertHasNoTableActionErrors();
        $draft = RuleVersion::where('status', 'draft')->firstOrFail();
        $this->assertTrue($version->fresh()->rules['transaction_rules'][1]['enabled']);
        foreach (['submit', 'approve', 'publish'] as $action) {
            app(Changes::class)->transition($this->staff, 'rules', $draft->id, 1, $action);
        }
        $this->eligibility('BUY_GOLD', 'buy')->assertCreated();
        $this->eligibility('SALE_GOLD', 'sale')->assertOk()->assertJsonPath('reason', 'trigger_disabled');
        foreach (['en', 'lo'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(ListRules::class)->mountTableAction('details', $draft->fresh())->assertMountedActionModalSee([__('feedback.rules_detail_note'), __('feedback.rules_detail_limit'), __('feedback.rules_detail_cooldown')]);
        }
        $rules['transaction_rules'][0]['max_responses'] = 4;
        $this->expectException(ValidationException::class);
        app(Changes::class)->ruleDraft($this->staff, $rules);
    }
}
