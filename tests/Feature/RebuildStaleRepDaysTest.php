<?php

namespace Tests\Feature;

use App\Jobs\ProcessRepDay;
use App\Models\SalesRep;
use App\Services\Tracking\RepDayProcessor;
use App\Services\Tracking\RepDayRevisions;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class RebuildStaleRepDaysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 18:30', 'Asia/Colombo'));
    }

    public function test_it_queues_outdated_and_never_built_past_days_only(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $revisions = app(RepDayRevisions::class);
        $processor = app(RepDayProcessor::class);

        // Fresh summary: no rebuild.
        DB::transaction(fn () => $revisions->bump($salesRep->id, ['2026-11-16']));
        $processor->process($salesRep->id, TrackingDay::parse('2026-11-16'));
        // Outdated summary (upload after processing): rebuild.
        $processor->process($salesRep->id, TrackingDay::parse('2026-11-17'));
        DB::transaction(fn () => $revisions->bump($salesRep->id, ['2026-11-17']));
        // Past day with uploads but never summarised: build.
        DB::transaction(fn () => $revisions->bump($salesRep->id, ['2026-11-18']));
        // Today without a summary is served live: nothing to do.
        DB::transaction(fn () => $revisions->bump($salesRep->id, ['2026-11-20']));

        $this->artisan('tracking:rebuild-stale')
            ->expectsOutputToContain('Queued 2 rebuild(s).')
            ->assertSuccessful();

        Queue::assertPushed(ProcessRepDay::class, 2);
        Queue::assertPushed(ProcessRepDay::class, fn (ProcessRepDay $job): bool => $job->date === '2026-11-17');
        Queue::assertPushed(ProcessRepDay::class, fn (ProcessRepDay $job): bool => $job->date === '2026-11-18');
    }

    public function test_it_reports_dispatch_failures_and_exits_with_failure_so_the_next_run_retries(): void
    {
        Exceptions::fake();
        $salesRep = SalesRep::factory()->create();
        DB::transaction(fn () => app(RepDayRevisions::class)->bump($salesRep->id, ['2026-11-18']));
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));

        $this->artisan('tracking:rebuild-stale')
            ->expectsOutputToContain('1 rebuild(s) could not be queued')
            ->assertFailed();

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_queued_rebuild_brings_the_day_up_to_date(): void
    {
        $salesRep = SalesRep::factory()->create();
        DB::transaction(fn () => app(RepDayRevisions::class)->bump($salesRep->id, ['2026-11-18']));

        $this->artisan('tracking:rebuild-stale')->assertSuccessful();

        $this->assertNotNull(app(RepDayRevisions::class)->freshSummary($salesRep->id, '2026-11-18'));
    }
}
