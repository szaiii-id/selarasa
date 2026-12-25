<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Payment Gateway Phase 3 crash recovery + lazy expiry sweeps
// (PRD-SR-PAY-003 §12). Run schedule:run every minute in production.
Schedule::command('payment:intents:expire')->everyMinute();
Schedule::command('payment:intents:retry-settlement')->everyMinute();
Schedule::command('payment:refunds:sync')->everyMinute();
