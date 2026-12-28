<?php

use App\Services\Ops\SchedulerHeartbeat;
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

Schedule::command('self-order:expire-pending')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->onOneServer();

Schedule::command('payment:reconcile-remote')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->onOneServer()
    ->onFailure(static function (): void {
        Log::error('Scheduled remote payment reconciliation failed.', [
            'command' => 'payment:reconcile-remote',
            'context' => 'payment_remote_reconciliation',
            'failed_at' => now()->toIso8601String(),
        ]);
    });

// Scheduler liveness heartbeat (PRD-SR-OPS-001): writes
// ops:scheduler:last_heartbeat_at to the shared cache store and optionally
// pings an external dead-man monitor without failing other scheduled tasks.
Schedule::call(static function (): void {
    app(SchedulerHeartbeat::class)->run();
})->name('ops:scheduler-heartbeat')->everyMinute()->withoutOverlapping(2)->onOneServer();
