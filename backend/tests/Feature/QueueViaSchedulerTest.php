<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\SerializableClosure\SerializableClosure;
use Tests\TestCase;

/**
 * On shared hosting the scheduler works through the queue each minute; elsewhere a real worker does.
 */
class QueueViaSchedulerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_scheduler_runs_the_queue_only_when_enabled()
    {
        $worker = $this->queueWorkerEvent();

        config(['wgad.queue_via_scheduler' => false]);
        $this->assertFalse($worker->filtersPass($this->app), 'off by default: a real worker handles the queue');

        config(['wgad.queue_via_scheduler' => true]);
        $this->assertTrue($worker->filtersPass($this->app));
        $this->assertSame('* * * * *', $worker->expression);
        $this->assertTrue($worker->withoutOverlapping, 'a long AI job must not get a second worker');
    }

    public function test_every_scheduled_task_runs_without_starting_a_process()
    {
        // Hostinger's PHP disables proc_open, which a Schedule::command() event needs.
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $this->assertInstanceOf(CallbackEvent::class, $event, "{$event->getSummaryForDisplay()} would start a separate process");
        }
    }

    public function test_the_scheduled_worker_processes_queued_jobs_and_stops()
    {
        config(['queue.default' => 'database', 'wgad.queue_via_scheduler' => true]);
        Queue::connection('database')->push(new CallQueuedClosure(
            new SerializableClosure(fn () => cache()->put('scheduled-worker-ran', true))
        ));
        $this->assertSame(1, DB::table('jobs')->count());

        $this->queueWorkerEvent()->run($this->app);

        $this->assertTrue(cache('scheduled-worker-ran'));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function queueWorkerEvent(): Event
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->description, 'queue:work'));

        $this->assertCount(1, $events);

        return $events->first();
    }
}
