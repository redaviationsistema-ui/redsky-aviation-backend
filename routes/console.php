<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('skygroup:expire-demos')->hourly();
Schedule::command('skygroup:expire-client-access')->hourly();
Schedule::command('skygroup:expire-subscriptions')->hourly();
Schedule::command('skygroup:expire-aircraft-subscriptions')->hourly()->withoutOverlapping();
Schedule::command('skygroup:expire-aircraft-holds')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('skygroup:expire-empty-leg-bookings')->everyMinute()->withoutOverlapping();
Schedule::command('skygroup:retry-empty-leg-refunds')->everyMinute()->withoutOverlapping();
Schedule::command('skygroup:process-empty-leg-notifications --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('skygroup:process-charter-notifications --limit=100')->everyMinute()->withoutOverlapping();
Schedule::command('skygroup:scan-empty-leg-reminders --limit=500')->everyMinute()->withoutOverlapping();
Schedule::command('skygroup:send-access-renewal-reminders')->dailyAt('09:00');
Schedule::command('skygroup:expire-quotes')->everyFifteenMinutes();
Schedule::command('skygroup:release-provider-payments')->dailyAt('02:00');
Schedule::command('crew:send-operational-reminders')->everyFifteenMinutes()->withoutOverlapping();
