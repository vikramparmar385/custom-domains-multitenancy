<?php

/*
 * The scheduler entry, plus the two processes that must run in production.
 * Merge the schedule into your own routes/console.php.
 *
 * Keep both workers running with Supervisor or systemd, and restart them on
 * every deploy with "php artisan queue:restart":
 *
 *     As the normal application user:
 *         php artisan queue:work database --queue=default
 *
 *     As the dedicated user that may write Apache config (see CommandRunner):
 *         php artisan queue:work database --queue=provisioning
 *
 * Renewal changes Apache too, so add the scheduler to that same user's crontab:
 *
 *     * * * * * cd /var/www/app && php artisan schedule:run
 */

use Illuminate\Support\Facades\Schedule;

// An odd minute avoids the busy moments when everyone else's renewals run.
Schedule::command('tenant-domains:renew-certificates')
    ->dailyAt('03:17')
    ->withoutOverlapping()
    ->onOneServer();
