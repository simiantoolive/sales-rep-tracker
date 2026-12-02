<?php

namespace Tests\Feature\Console\Commands;

use App\Jobs\ProcessShiftDay;
use App\Models\RepDayRevision;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DispatchStaleShiftDaysTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dispatches_jobs_only_for_missing_behind_or_stale_summaries(): void
    {
        Queue::fake();

        // 1. Revision without a summary -> MUST dispatch.
        $missingShift = Shift::factory()->create();
        RepDayRevision::factory()->for($missingShift)->create([
            'tracked_on' => '2026-12-01',
            'revision' => 1,
        ]);

        // 2. Summary whose source_revision is behind revision -> MUST dispatch.
        $behindShift = Shift::factory()->create();
        RepDayRevision::factory()->for($behindShift)->create([
            'tracked_on' => '2026-12-01',
            'revision' => 3,
        ]);
        RepDaySummary::factory()->for($behindShift)->processed(2)->create([
            'tracked_on' => '2026-12-01',
            'is_stale' => false,
        ]);

        // 3. Summary marked stale -> MUST dispatch.
        $staleShift = Shift::factory()->create();
        RepDayRevision::factory()->for($staleShift)->create([
            'tracked_on' => '2026-12-01',
            'revision' => 2,
        ]);
        RepDaySummary::factory()->for($staleShift)->processed(2)->create([
            'tracked_on' => '2026-12-01',
            'is_stale' => true,
        ]);

        // 4. Fresh, up-to-date summary -> MUST NOT dispatch.
        $freshShift = Shift::factory()->create();
        RepDayRevision::factory()->for($freshShift)->create([
            'tracked_on' => '2026-12-01',
            'revision' => 2,
        ]);
        RepDaySummary::factory()->for($freshShift)->processed(2)->create([
            'tracked_on' => '2026-12-01',
            'is_stale' => false,
        ]);

        // 5. Shift with no revision -> MUST NOT dispatch or invent a revision.
        Shift::factory()->create();

        $this->artisan('tracking:dispatch-processing')->assertSuccessful();

        Queue::assertPushed(ProcessShiftDay::class, 3);
        Queue::assertPushed(ProcessShiftDay::class, fn (ProcessShiftDay $job): bool => $job->shiftId === $missingShift->id && $job->trackedOn === '2026-12-01');
        Queue::assertPushed(ProcessShiftDay::class, fn (ProcessShiftDay $job): bool => $job->shiftId === $behindShift->id && $job->trackedOn === '2026-12-01');
        Queue::assertPushed(ProcessShiftDay::class, fn (ProcessShiftDay $job): bool => $job->shiftId === $staleShift->id && $job->trackedOn === '2026-12-01');
        Queue::assertNotPushed(ProcessShiftDay::class, fn (ProcessShiftDay $job): bool => $job->shiftId === $freshShift->id);

        $this->assertSame(4, RepDayRevision::query()->count());
    }

    public function test_job_processes_shift_day_and_uses_without_overlapping_middleware(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
        ]);

        app(LocationIngestor::class)->ingest($rep, $shift, [
            [
                'reading_id' => (string) Str::uuid(),
                'latitude' => 12.971000,
                'longitude' => 77.592000,
                'recorded_at' => CarbonImmutable::parse('2026-12-01 09:10:00', 'UTC'),
                'accuracy_meters' => 8.0,
                'speed_mps' => 0.5,
            ],
        ]);

        $job = new ProcessShiftDay($shift->id, '2026-12-01');
        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame("process-shift-day:{$shift->id}:2026-12-01", $middleware[0]->key);

        ProcessShiftDay::dispatchSync($shift->id, '2026-12-01');

        $summary = RepDaySummary::query()->sole();
        $this->assertFalse($summary->is_stale);
        $this->assertSame(1, $summary->source_revision);
        $this->assertSame(1, $summary->ping_count);
    }

    public function test_scheduler_registers_dispatch_command_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'tracking:dispatch-processing'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }
}
