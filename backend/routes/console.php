<?php

use Illuminate\Support\Facades\Schedule;

/*
| Housekeeping. Runs when the scheduler is active: `php artisan schedule:work` (or a cron / Task Scheduler entry
| calling `php artisan schedule:run` every minute, see README).
*/
Schedule::command('auth:clear-resets')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('queue:prune-batches --hours=48')->daily();
