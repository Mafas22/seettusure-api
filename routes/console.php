<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automated Weekly & Monthly Financial Reports (Feature 18)
Schedule::command('seettu:generate-reports --type=weekly')->weeklyOn(1, '08:00');
Schedule::command('seettu:generate-reports --type=monthly')->monthlyOn(1, '08:00');

// Automatic Payment Reminders & Failed Delivery Retries (Feature 22)
Schedule::command('seettu:send-reminders')->dailyAt('08:30');
Schedule::command('seettu:send-reminders --retry-only')->hourly();
