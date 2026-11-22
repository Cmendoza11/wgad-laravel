<?php

use App\Models\ErrorLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| Scheduled tasks. They run when a cron entry calls `php artisan schedule:run` every minute (or `schedule:work`).
| Every task runs inside the scheduler's own process (Schedule::call + Artisan::call): shared hosting such as
| Hostinger disables proc_open, which Schedule::command needs to start a separate process.
*/

// Housekeeping: expired password-reset tokens, old failed jobs and job batches.
Schedule::call(fn () => Artisan::call('auth:clear-resets'))->name('auth:clear-resets')->daily();
Schedule::call(fn () => Artisan::call('queue:prune-failed', ['--hours' => 168]))->name('queue:prune-failed')->daily();
Schedule::call(fn () => Artisan::call('queue:prune-batches', ['--hours' => 48]))->name('queue:prune-batches')->daily();
// Error logs: resolved ones after 90 days, unresolved ones that stopped happening after 180 days (ErrorLog::prunable).
Schedule::call(fn () => Artisan::call('model:prune', ['--model' => [ErrorLog::class]]))->name('model:prune')->daily();

/*
| Shared hosting (WGAD_QUEUE_VIA_SCHEDULER=true): no worker can stay running, so each minute's scheduler run works
| through the queue and stops when it is empty. --max-time ends it before the next minute; withoutOverlapping keeps
| a long AI job from getting a second worker. --timeout stays above WGAD_AI_TIMEOUT (50 s).
*/
Schedule::call(fn () => Artisan::call('queue:work', [
    '--stop-when-empty' => true,
    '--tries' => 1,
    '--timeout' => 120,
    '--max-time' => 50,
]))
    ->name('queue:work --stop-when-empty')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(fn (): bool => (bool) config('wgad.queue_via_scheduler'));
