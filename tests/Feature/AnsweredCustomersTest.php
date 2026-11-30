<?php

namespace Tests\Feature;

use App\Application\Changes;
use App\Application\Cohorts;
use App\Application\Customers as CustomerService;
use App\Application\PopupPolicy;
use App\Application\TableExportColumns;
use App\Filament\Pages\CustomerDetail;
use App\Filament\Pages\Customers;
use App\Filament\Resources\Pages\ListFeedback;
use App\Models\CohortMember;
use App\Models\FeedbackResponse;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class AnsweredCustomersTest extends FeedbackTest
{
    private function popupResponse(string $submission, string $actor, string $type = 'BUY_GOLD', array $answers = []): FeedbackResponse
    {
        $eligibility = $this->eligibilityData();
        $eligibility['actor_user_id'] = $actor;
        $eligibility['transaction_context']['transaction_type'] = $type;
        $eligibility['transaction_context']['transaction_id'] = 'transaction-'.$submission;
        $invitation = $this->withHeaders(['Authorization' => 'Bearer test-service-token', 'X-Service-ID' => 'app-backend', 'Idempotency-Key' => 'invite-'.$submission])
            ->postJson('/internal/v1/feedback/eligibility', $eligibility)->assertCreated()->json('invitation_id');
        $payload = $this->payload($submission, $actor);
        $payload['source'] = 'auto_prompt';
        $payload['invitation_id'] = $invitation;
        if ($answers !== []) {
            $payload['answers'] = $answers;
        }
        $id = $this->api($payload, $submission)->assertCreated()->json('response_id');

        return FeedbackResponse::findOrFail($id);
    }

    public function test_answered_pages_work_without_user_service_or_a_customer_snapshot(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake();
        $answered = $this->popupResponse('answered-only', 'respondent');
        $empty = $answered->replicate(['invitation_id']);
        $empty->fill(['actor_user_id' => 'no-answers', 'client_submission_id' => 'empty-response'])->save();
        $newerEmpty = $answered->replicate(['invitation_id']);
        $newerEmpty->fill(['client_submission_id' => 'newer-empty-response', 'received_at' => now()->addSecond()])->save();
        $this->assertDatabaseCount('cohort_snapshots', 0);
        $this->actingAs($this->staff);
        $rows = app(CustomerService::class)->transactions($this->staff, [])->get();
        $this->assertCount(1, $rows);
        $this->assertSame('respondent', $rows[0]->actor_user_id);
        $this->assertSame(1, (int) $rows[0]->response_count);
        $this->assertSame($answered->id, $rows[0]->latestFilteredResponse->id);
        Livewire::test(Customers::class)->assertCanSeeTableRecords($rows)->assertCountTableRecords(1)
            ->assertTableColumnDoesNotExist('response_status')->assertDontSee(__('feedback.no_snapshot'))
            ->assertDontSee(__('feedback.customer_unanswered_hint'))->assertDontSee(__('feedback.customer_data_source'));
        Livewire::test(ListFeedback::class)
            ->assertCanNotSeeTableRecords([$answered, $empty, $newerEmpty])->assertCountTableRecords(0);
        $detail = Livewire::test(CustomerDetail::class, ['record' => $rows[0]->id])->assertSee('5 / 5');
        $this->assertSame(1, $detail->instance()->responses->total());
        Http::assertNothingSent();
    }

    public function test_customer_page_excludes_imported_nonrespondents_and_applies_response_date_range(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake();
        $cohorts = app(Cohorts::class);
        [$snapshot] = $cohorts->start('user-adapter', 'answered-roster', [
            'external_id' => 'answered-roster', 'captured_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'expected_count' => 2, 'expected_batches' => 1, 'identity_type' => 'account',
        ]);
        $cohorts->members('user-adapter', 'answered-members', $snapshot['snapshot_id'], ['batch_id' => 'batch-1', 'members' => [
            ['actor_user_id' => 'answered', 'identity_complete' => true],
            ['actor_user_id' => 'unanswered', 'identity_complete' => true],
        ]]);
        $cohorts->complete('user-adapter', 'answered-complete', $snapshot['snapshot_id']);
        $this->popupResponse('answer', 'answered');
        $members = CohortMember::orderBy('actor_user_id')->get();
        $this->actingAs($this->staff);
        $transactionRow = app(CustomerService::class)->transactions($this->staff, [])->firstOrFail();
        $page = Livewire::test(Customers::class)->assertCanSeeTableRecords([$transactionRow])
            ->assertCanNotSeeTableRecords([$members[1]])->assertCountTableRecords(1);
        $tomorrow = now()->addDay()->toDateString();
        $page->set('filters.until', $tomorrow)->set('filters.from', $tomorrow)->assertCountTableRecords(0);
        Http::assertNothingSent();
    }

    public function test_customers_tab_counts_only_popup_answers_and_keeps_feedback_history_sources(): void
    {
        $this->freezeTime();
        $popup = $this->popupResponse('popup', 'popup-customer');
        $manual = FeedbackResponse::findOrFail($this->api($this->payload('manual', 'manual-customer'), 'manual')->assertCreated()->json('response_id'));
        $sameCustomerManual = FeedbackResponse::findOrFail($this->api($this->payload('mixed', 'popup-customer'), 'mixed')->assertCreated()->json('response_id'));
        $this->actingAs($this->staff);
        $rows = app(CustomerService::class)->transactions($this->staff, [])->get();
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]->response_count);
        $this->assertSame($popup->id, $rows[0]->latestFilteredResponse->id);
        $page = Livewire::test(Customers::class)->assertCanSeeTableRecords($rows)->assertCountTableRecords(1);
        $page->set('filters.source', 'always_on')->assertCanSeeTableRecords($rows)->assertCountTableRecords(1);
        $url = $page->instance()->getTable()->getAction('history')->record($rows[0])->getUrl();
        $this->assertStringContainsString('auto_prompt', $url);
        $this->get($url)->assertOk()->assertSee('5 / 5');
        $detail = Livewire::withQueryParams(['filters' => ['source' => 'auto_prompt']])
            ->test(CustomerDetail::class, ['record' => $rows[0]->id]);
        $this->assertSame(1, $detail->instance()->responses->total());
        $this->assertSame($popup->id, $detail->instance()->responses->first()->id);
        Livewire::test(ListFeedback::class)->assertCanSeeTableRecords([$manual, $sameCustomerManual])
            ->assertCanNotSeeTableRecords([$popup]);
    }

    public function test_inline_popup_answers_split_each_transaction_into_its_own_row_and_keep_newest_first(): void
    {
        $this->freezeTime();
        config(['feedback.test_unlimited_popup' => true]);
        $draft = $this->draft();
        $draft['code'] = 'inline-answers';
        $draft['questions'][0]['rating_reasons_enabled'] = true;
        $draft['questions'][0]['rating_reasons_required'] = false;
        foreach (range(5, 1) as $rating) {
            $draft['questions'][0]['rating_reasons'][$rating] = [['code' => 'fast', 'label' => ['en' => 'Fast response', 'lo' => 'Fast response']]];
        }
        $draft['questions'][] = ['code' => 'support', 'type' => 'rating', 'label' => ['en' => 'Support question', 'lo' => 'Support question'],
            'required' => false, 'max_length' => 100, 'max_choices' => 1, 'options' => []];
        $changes = app(Changes::class);
        $this->survey = $changes->surveyDraft($this->staff, $draft);
        $rules = $changes->ruleDraft($this->staff, PopupPolicy::normalizeRules([
            'channels' => ['auto_prompt' => true, 'always_on' => true], 'transaction_types' => ['BUY_GOLD', 'SALE_GOLD'],
            'rate_limit' => 5, 'rate_window_seconds' => 3600, 'invitation_ttl_seconds' => 86400,
        ]));
        foreach ([['survey', $this->survey], ['rules', $rules]] as [$type, $version]) {
            foreach (['submit', 'approve', 'publish'] as $action) {
                $changes->transition($this->staff, $type, $version->id, 1, $action);
            }
        }
        $overall = $this->survey->questions()->where('code', 'overall')->firstOrFail();
        $support = $this->survey->questions()->where('code', 'support')->firstOrFail();
        $older = $this->popupResponse('inline-old', 'a-older', answers: [
            ['question_id' => $overall->id, 'rating_value' => 5, 'option_ids' => [$overall->options()->firstOrFail()->id], 'text_value' => '<script>older-answer</script>'],
            ['question_id' => $support->id, 'rating_value' => 4, 'text_value' => 'Second question answer'],
        ]);
        $this->travel(1)->minute();
        $sale = $this->popupResponse('inline-sale', 'a-older', 'SALE_GOLD', [
            ['question_id' => $overall->id, 'rating_value' => 2, 'text_value' => 'Sale comment'],
            ['question_id' => $support->id, 'rating_value' => 3, 'text_value' => 'Another support answer'],
        ]);
        $this->travel(1)->minute();
        $newest = $this->popupResponse('inline-newest', 'z-newest');
        $manual = $this->payload('inline-manual', 'a-older');
        $manual['answers'][0]['text_value'] = 'Manual form answer';
        $this->api($manual, 'inline-manual')->assertCreated();
        $this->actingAs($this->staff);
        $older->update(['customer_phone' => '02011110000']);
        $sale->update(['customer_phone' => '02022220000']);
        $rows = app(CustomerService::class)->transactions($this->staff, [])->get()->keyBy('latest_response_id');
        $this->assertCount(3, $rows);
        $this->assertCount(3, $rows->pluck('id')->unique());
        $this->assertSame(1, (int) $rows[$older->id]->response_count);
        $this->assertFalse($rows[$older->id]->relationLoaded('responses'));
        $page = Livewire::test(Customers::class)->assertCanSeeTableRecords([$rows[$newest->id], $rows[$sale->id], $rows[$older->id]], inOrder: true)->assertCountTableRecords(3)
            ->assertTableColumnExists('transaction_type')->assertTableColumnDoesNotExist('answers')->assertTableColumnDoesNotExist('response_status')
            ->assertTableColumnExists('question')->assertTableColumnExists('rating')->assertTableColumnExists('selected_answers')->assertTableColumnExists('feedback_text')
            ->assertSee('Support question')->assertSee('Second question answer')->assertSee('Fast response')
            ->assertSee('Sale comment')->assertSee('Another support answer')->assertSee('4 / 5')->assertSee('3 / 5')
            ->assertSee('&lt;script&gt;older-answer&lt;/script&gt;', false)->assertDontSee('<script>older-answer</script>', false)
            ->assertDontSee('Manual form answer');
        foreach ($page->instance()->filtersForm->getComponents() as $field) {
            if (in_array($field->getName(), ['survey_id', 'rating', 'transaction_type'], true)) {
                $this->assertSame(__('feedback.filter_all'), $field->getPlaceholder());
            }
        }
        $exported = TableExportColumns::customerRow($rows[$older->id], ['transaction_type', 'question', 'rating', 'selected_answers', 'feedback_text'], 1, 'en', false);
        $this->assertSame('Buy gold', $exported[0]);
        $this->assertStringContainsString('Support question', $exported[1]);
        $this->assertStringContainsString('4 / 5', $exported[2]);
        $this->assertSame('Fast response', $exported[3]);
        $this->assertStringContainsString('older-answer', $exported[4]);
        $this->assertStringContainsString('Second question answer', $exported[4]);
        $this->assertStringNotContainsString('Sale comment', $exported[4]);
        $this->assertStringNotContainsString('Manual form answer', $exported[4]);
        $saleExport = TableExportColumns::customerRow($rows[$sale->id], ['transaction_type', 'feedback_text'], 2, 'en', false);
        $this->assertSame('Sell gold', $saleExport[0]);
        $this->assertStringContainsString('Sale comment', $saleExport[1]);
        $this->assertStringNotContainsString('older-answer', $saleExport[1]);
        $url = $page->instance()->getTable()->getAction('history')->record($rows[$sale->id])->getUrl();
        $this->assertStringContainsString('/admin/customers/', $url);
        $this->assertStringContainsString('response_id='.$sale->id, $url);
        $this->get($url)->assertOk()->assertSee('Sale comment')->assertDontSee('older-answer');
        $page->set('tableSearch', '02011110000')->assertCanSeeTableRecords([$rows[$older->id]])
            ->assertCanNotSeeTableRecords([$rows[$sale->id], $rows[$newest->id]])->assertCountTableRecords(1);
        $page->set('tableSearch', '')->set('filters.transaction_type', 'SALE_GOLD')->assertCanSeeTableRecords([$rows[$sale->id]])
            ->assertCanNotSeeTableRecords([$rows[$older->id], $rows[$newest->id]])->assertSee('Sale comment')->assertDontSee('older-answer');
        $page->set('filters.transaction_type', null)->set('filters.rating', 2)->assertSee('Another support answer')
            ->assertDontSee('Second question answer')->assertCanNotSeeTableRecords([$rows[$newest->id]])->assertCountTableRecords(1);
        $page->call('exportRoster', 'xlsx')->assertFileDownloaded('easy-gold-customers.xlsx');
        $page->call('exportRoster', 'pdf')->assertFileDownloaded('easy-gold-customers.pdf');
        $viewer = User::factory()->create(['active' => true, 'permissions' => ['customers.read', 'report.export']]);
        $this->actingAs($viewer);
        Livewire::test(Customers::class)->assertTableColumnHidden('feedback_text')->assertTableColumnHidden('transaction_type')
            ->assertDontSee('Sale comment')->assertDontSee('older-answer');
        $limited = app(CustomerService::class)->transactions($viewer, [])->firstOrFail();
        $this->assertFalse($limited->relationLoaded('responses'));
        $this->assertArrayNotHasKey('latest_response_id', $limited->getAttributes());
        $this->assertArrayNotHasKey('phone', $limited->getAttributes());
    }
}
