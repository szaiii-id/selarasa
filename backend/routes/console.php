<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Payment Gateway Phase 3 crash recovery + lazy expiry sweeps
// (PRD-SR-PAY-003 §12). Run schedule:run every minute in production.
// Short overlap locks (5 minutes) avoid a 24-hour lockout if a worker is
// killed mid-command. onOneServer requires a shared cache store (Redis).
foreach ([
    'payment:intents:expire',
    'payment:intents:retry-settlement',
    'payment:refunds:sync',
] as $paymentRecoveryCommand) {
    Schedule::command($paymentRecoveryCommand)
        ->everyMinute()
        ->withoutOverlapping(5)
        ->onOneServer()
        ->onFailure(static function () use ($paymentRecoveryCommand): void {
            Log::error('Scheduled payment recovery command failed.', [
                'command' => $paymentRecoveryCommand,
                'context' => 'payment_gateway_recovery',
                'failed_at' => now()->toIso8601String(),
            ]);
        });
}
