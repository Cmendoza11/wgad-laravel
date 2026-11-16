<?php

use Illuminate\Support\Facades\Schedule;

/*
| Housekeeping. Runs when the scheduler is active: `php artisan schedule:work` (or a cron / Task Scheduler entry
| calling `php artisan schedule:run` every minute, see README).
*/
Schedule::command('auth:clear-resets')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('queue:prune-batches --hours=48')->daily();

/*
| Shared hosting (WGAD_QUEUE_VIA_SCHEDULER=true): no worker can stay running, so each minute's scheduler run works
| through the queue and stops when it is empty. --max-time ends it before the next minute; withoutOverlapping keeps
| a long AI job from getting a second worker. --timeout stays above WGAD_AI_TIMEOUT (50 s).
*/
Schedule::command('queue:work --stop-when-empty --tries=1 --timeout=120 --max-time=50')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(fn (): bool => (bool) config('wgad.queue_via_scheduler'));
