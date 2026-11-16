<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * On shared hosting the scheduler works through the queue each minute; elsewhere a real worker does.
 */
class QueueViaSchedulerTest extends TestCase
{
    public function test_the_scheduler_runs_the_queue_only_when_enabled()
    {
        $worker = $this->queueWorkerEvent();

        config(['wgad.queue_via_scheduler' => false]);
        $this->assertFalse($worker->filtersPass($this->app), 'off by default: a real worker handles the queue');

        config(['wgad.queue_via_scheduler' => true]);
        $this->assertTrue($worker->filtersPass($this->app));
        $this->assertSame('* * * * *', $worker->expression);
        $this->assertStringContainsString('--stop-when-empty', $worker->command);
        $this->assertTrue($worker->withoutOverlapping, 'a long AI job must not get a second worker');
    }

    private function queueWorkerEvent(): Event
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'queue:work'));

        $this->assertCount(1, $events);

        return $events->first();
    }
}
