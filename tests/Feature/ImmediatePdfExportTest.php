<?php

namespace Tests\Feature;

use App\Application\ExportRenderer;
use App\Application\Exports;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Reports;
use App\Jobs\BuildFeedbackExport;
use App\Models\ExportJob;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;

class ImmediatePdfExportTest extends FeedbackTest
{
    private function prepareExport(): void
    {
        Storage::fake('local');
        Queue::fake([BuildFeedbackExport::class]);
        $this->api($this->payload('immediate-pdf'), 'immediate-pdf')->assertCreated();
        $this->actingAs($this->staff);
    }

    private function assertReadyPdf(): void
    {
        $job = ExportJob::sole();
        $this->assertSame('ready', $job->status);
        $this->assertSame('pdf', $job->format);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($job->file_ref));
        Queue::assertNothingPushed();
    }

    public function test_immediate_dashboard_pdf_download_does_not_wait_for_a_worker_or_show_queued_notification(): void
    {
        $this->prepareExport();
        app()->setLocale('lo');
        Livewire::test(Dashboard::class)->assertSee('ຄຳຄິດເຫັນລ່າສຸດ')
            ->assertDontSee('ຄຳຄິດເຫັນຫຼ້າສຸດ')
            ->callAction('exportPdf')->assertHasNoActionErrors()
            ->assertFileDownloaded('easy-gold-feedback.pdf')->assertNotNotified();
        $this->assertReadyPdf();
    }

    public function test_immediate_reports_pdf_download_does_not_show_queued_notification(): void
    {
        $this->prepareExport();
        Livewire::test(Reports::class)->call('createExport', 'pdf')
            ->assertFileDownloaded('easy-gold-feedback.pdf')->assertNotNotified();
        $this->assertReadyPdf();
    }

    public function test_immediate_pdf_failure_is_recorded_and_does_not_leave_a_queued_job(): void
    {
        $this->prepareExport();
        $renderer = \Mockery::mock(new ExportRenderer);
        $renderer->shouldReceive('write')->once()->andThrow(new RuntimeException('Render failed'));
        $this->app->instance(ExportRenderer::class, $renderer);
        try {
            app(Exports::class)->create($this->staff, [], 'pdf');
            $this->fail('A rendering failure must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Render failed', $exception->getMessage());
        }
        $job = ExportJob::sole();
        $this->assertSame('failed', $job->status);
        $this->assertNotNull($job->error);
        $this->assertNull($job->file_ref);
        $this->assertSame([], Storage::disk('local')->allFiles('exports'));
        Queue::assertNothingPushed();
    }

    public function test_immediate_pdf_still_requires_export_permission_before_creating_a_job(): void
    {
        $this->prepareExport();
        $viewer = User::factory()->create(['active' => true, 'permissions' => ['feedback.read']]);
        try {
            app(Exports::class)->create($viewer, [], 'pdf');
            $this->fail('An export permission is required.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('export_jobs', 0);
        }
        Queue::assertNothingPushed();
    }
}
