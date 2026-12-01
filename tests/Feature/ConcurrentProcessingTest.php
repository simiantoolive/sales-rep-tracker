<?php

namespace Tests\Feature;

use App\Jobs\ProcessRepDay;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Services\Tracking\DayReportService;
use App\Services\Tracking\LocationIngestor;
use App\Services\Tracking\RepDayProcessor;
use App\Services\Tracking\RepDayRevisions;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

/**
 * Deterministically interleaves an upload between the processor's read of the
 * raw pings and its write of the summary: the exact window in which data used
 * to be lost while the summary was marked fresh.
 */
class ConcurrentProcessingTest extends TestCase
{
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-19';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 18:30', 'Asia/Colombo'));
    }

    public function test_an_upload_committed_while_a_day_is_processed_is_never_lost(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $day = TrackingDay::parse(self::DATE);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 20, 6.9271, 79.8612));
        $this->afterProcessorReadsPings(function () use ($salesRep): void {
            app(LocationIngestor::class)->ingest($salesRep, [
                ['latitude' => 6.95, 'longitude' => 79.9, 'recorded_at' => '2026-11-19T10:00:00+05:30'],
            ]);
        });

        app(RepDayProcessor::class)->process($salesRep->id, $day);

        $revisions = app(RepDayRevisions::class);
        $this->assertSame(41, RepDaySummary::query()->sole()->ping_count);
        $this->assertNull($revisions->freshSummary($salesRep->id, self::DATE), 'A summary that may have missed an upload must not be trusted.');
        $this->assertSame(42, app(DayReportService::class)->forDay($salesRep, $day)->pingCount);
        Queue::assertPushed(ProcessRepDay::class, fn (ProcessRepDay $job): bool => $job->salesRepId === $salesRep->id && $job->date === self::DATE);

        (new ProcessRepDay($salesRep->id, self::DATE))->handle(app(RepDayProcessor::class), $revisions);

        $this->assertSame(42, $revisions->freshSummary($salesRep->id, self::DATE)?->ping_count);
    }

    public function test_the_processor_queues_a_follow_up_even_when_the_uploads_own_dispatch_was_lost(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 20, 6.9271, 79.8612));
        $this->afterProcessorReadsPings(function () use ($salesRep): void {
            // An upload that committed but whose rebuild dispatch never reached the queue.
            DB::transaction(fn () => app(RepDayRevisions::class)->bump($salesRep->id, [self::DATE]));
        });

        app(RepDayProcessor::class)->process($salesRep->id, TrackingDay::parse(self::DATE));

        Queue::assertPushed(ProcessRepDay::class, 1);
    }

    public function test_a_slower_run_cannot_overwrite_a_summary_built_from_newer_data(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $day = TrackingDay::parse(self::DATE);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 20, 6.9271, 79.8612));
        $this->afterProcessorReadsPings(function () use ($salesRep, $day): void {
            app(LocationIngestor::class)->ingest($salesRep, [
                ['latitude' => 6.95, 'longitude' => 79.9, 'recorded_at' => '2026-11-19T10:00:00+05:30'],
            ]);
            app(RepDayProcessor::class)->process($salesRep->id, $day);
        });

        app(RepDayProcessor::class)->process($salesRep->id, $day);

        $summary = RepDaySummary::query()->sole();
        $this->assertSame(1, $summary->source_revision);
        $this->assertSame(42, $summary->ping_count);
        $this->assertNotNull(app(RepDayRevisions::class)->freshSummary($salesRep->id, self::DATE));
    }

    public function test_repeated_rebuild_requests_are_all_queued_and_redundant_ones_are_no_ops(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 20, 6.9271, 79.8612));

        ProcessRepDay::dispatch($salesRep->id, self::DATE);
        ProcessRepDay::dispatch($salesRep->id, self::DATE);
        Queue::assertPushed(ProcessRepDay::class, 2);

        $processor = app(RepDayProcessor::class);
        $revisions = app(RepDayRevisions::class);
        (new ProcessRepDay($salesRep->id, self::DATE))->handle($processor, $revisions);
        $firstSummaryId = RepDaySummary::query()->sole()->id;
        (new ProcessRepDay($salesRep->id, self::DATE))->handle($processor, $revisions);

        $this->assertSame($firstSummaryId, RepDaySummary::query()->sole()->id, 'A rebuild of an up-to-date day must not redo the work.');
    }

    /**
     * Runs $interleave exactly once, right after the processor's ordered read of raw pings.
     */
    private function afterProcessorReadsPings(Closure $interleave): void
    {
        $hasRun = false;

        DB::listen(function (QueryExecuted $query) use (&$hasRun, $interleave): void {
            if ($hasRun || ! str_contains($query->sql, 'location_pings') || ! str_contains($query->sql, 'order by')) {
                return;
            }

            $hasRun = true;
            $interleave();
        });
    }
}
