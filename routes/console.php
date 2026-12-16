<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Task-due, hearing-approaching and invoice-overdue notifications. This does
// nothing on its own -- the server needs one cron entry running
// `php artisan schedule:run` every minute, which is what actually decides
// when to fire this. See app/Console/Commands/SendDeadlineNotifications.php.
Schedule::command('app:send-deadline-notifications')->dailyAt('07:00');

// Compliance health check. Serious problems are emailed on the hour.
// The weekly summary is every Monday morning. The monthly report, with a
// PDF, goes to the firm's partners and COFA on the 1st. All three only
// email the firm's own staff. The server still needs schedule:run each minute.
Schedule::command('app:health-check-scan')->hourlyAt(20)->withoutOverlapping();
Schedule::command('app:health-check-weekly')->weeklyOn(1, '07:30')->withoutOverlapping();
Schedule::command('app:health-check-monthly')->monthlyOn(1, '07:45')->withoutOverlapping();

// Client payment reminders (due soon / due today / 7, 14 and 30 days
// overdue). Opt-in per firm under Settings -> Company. See
// app/Console/Commands/SendInvoiceReminders.php.
Schedule::command('app:send-invoice-reminders')->dailyAt('08:00');

// Fallback queue worker. Invoice emails are queued so a slow SMTP server
// cannot block a request and failures can be retried. On hosts that do not
// run a permanent worker (Horizon/supervisor), this drains the queue once a
// minute using the same cron entry the schedule already needs. Harmless when
// a real worker is also running.
Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=50')
    ->everyMinute()
    ->withoutOverlapping();

// Forgotten timers: if an employee forgets to checkout, the TimeSession row
// keeps counting forever (elapsed_minutes grows without bound) while the PHP
// session may already be gone — so the dashboard shows "Start timer" while
// server still counts. This hourly job auto-checks out anything older than
// 12h. See app/Console/Commands/AutoCheckoutStaleSessions.php.
Schedule::command('app:auto-checkout-stale-sessions')->hourly();
