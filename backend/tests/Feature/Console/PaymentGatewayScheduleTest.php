<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    app(Kernel::class)->bootstrap();
});

/**
 * @return array<string, Event>
 */
function paymentRecoveryScheduleEvents(): array
{
    $commands = [
        'payment:intents:expire',
        'payment:intents:retry-settlement',
        'payment:refunds:sync',
    ];

    $events = [];

    foreach (app(Schedule::class)->events() as $event) {
        foreach ($commands as $command) {
            if (str_contains((string) $event->command, $command)) {
                $events[$command] = $event;
            }
        }
    }

    return $events;
}

it('guards payment recovery schedules with short overlap locks, single-server coordination and failure logging', function () {
    $events = paymentRecoveryScheduleEvents();

    expect(array_keys($events))->toBe([
        'payment:intents:expire',
        'payment:intents:retry-settlement',
        'payment:refunds:sync',
    ]);

    Log::spy();
    $loggedContexts = [];

    foreach ($events as $event) {
        expect($event->expression)->toBe('* * * * *')
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(5)
            ->and($event->onOneServer)->toBeTrue();

        $event->exitCode = 1;
        $event->callAfterCallbacks(app());
    }

    Log::shouldHaveReceived('error')
        ->times(3)
        ->withArgs(function (string $message, array $context) use (&$loggedContexts): bool {
            $loggedContexts[] = $context;

            return $message === 'Scheduled payment recovery command failed.'
                && ($context['context'] ?? null) === 'payment_gateway_recovery'
                && is_string($context['failed_at'] ?? null)
                && ! array_key_exists('secret', $context);
        });

    $loggedCommands = array_column($loggedContexts, 'command');
    sort($loggedCommands);

    expect($loggedCommands)->toBe([
        'payment:intents:expire',
        'payment:intents:retry-settlement',
        'payment:refunds:sync',
    ]);
});
