<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Spatie\Health\Commands\ScheduleCheckHeartbeatCommand;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Where a failing scheduled task's output is mailed: the backup notification
// recipients (Backup & Health page, else MAIL_BACKUP_RECIPIENT). Read from the
// config, not env(): with the config cached in production env() returns null.
$mailFailuresTo = array_values(array_filter((array) config('backup.notifications.mail.to')));
$mailFailures = static fn (Event $event) => $mailFailuresTo !== []
    ? $event->emailOutputOnFailure($mailFailuresTo)
    : $event;

// Daily backup at 02:30 UTC. Cleanup runs 30 min later so the daily backup is
// in place before pruning. See docs/operations/backup.md for restore procedure.
Schedule::command('backup:clean')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->tap($mailFailures);

Schedule::command('backup:run')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->tap($mailFailures);

// Audit retention: delete audit rows older than the threshold saved on the
// Audit settings page (0 = keep forever, the command then does nothing).
Schedule::command('nra:prune-audits')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->tap($mailFailures);

// Daily monitor check — verifies every destination has a recent backup and
// is within its size limit, the morning after the nightly run.
Schedule::command('backup:monitor')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->tap($mailFailures);

// spatie/laravel-health's Schedule check reads a heartbeat this command writes
// every minute; without it the check reported "The schedule did not run yet"
// forever, even with the scheduler running.
Schedule::command(ScheduleCheckHeartbeatCommand::class)->everyMinute();

// spatie/laravel-health — refresh the cached results consumed by the public
// `/health` JSON endpoint (RFQ-2026-06 §3.4.1). Every 5 minutes is the upstream
// recommended cadence; the result store keeps the last run for instant probes.
Schedule::command('health:check')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    // If health:check itself fails (db down, disk full) we want a paging
    // signal — without this the /health JSON serves stale results silently.
    ->tap($mailFailures);

// Weekly operations digest emailed Monday 08:00 to super_admin + admin.
// Replaces "did anyone log in this week?" with a proactive single-page
// summary (RFQ-2026-06 value-add beyond §3.2).
Schedule::command('nra:send-weekly-digest')
    ->mondays()
    ->at('08:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->tap($mailFailures);
