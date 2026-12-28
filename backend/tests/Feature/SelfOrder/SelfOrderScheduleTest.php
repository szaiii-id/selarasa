<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

beforeEach(function () {
    app(Kernel::class)->bootstrap();
});

it('schedules self-order expiry every minute with a short overlap lock and single-server coordination', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($item): bool => str_contains((string) $item->command, 'self-order:expire-pending'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2)
        ->and($event->onOneServer)->toBeTrue();
});
