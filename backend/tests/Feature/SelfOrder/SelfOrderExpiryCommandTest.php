<?php

use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SelfOrderApiWorld;

uses(RefreshDatabase::class, SelfOrderApiWorld::class);

beforeEach(function () {
    $this->setUpSelfOrderWorld();
});

it('expires overdue pending self-order requests and records one idempotent expiry event', function () {
    $first = $this->submitPublic()->assertCreated();
    $second = $this->submitPublic()->assertCreated();
    $firstId = SelfOrderRequest::query()->where('request_code', $first->json('data.request.request_code'))->value('id');
    $secondId = SelfOrderRequest::query()->where('request_code', $second->json('data.request.request_code'))->value('id');

    SelfOrderRequest::query()->whereKey($firstId)->update(['expires_at' => now()->subMinute()]);

    expect(Artisan::call('self-order:expire-pending'))->toBe(0)
        ->and((string) Artisan::output())->toContain('Expired 1 pending self-order request(s).');

    expect(SelfOrderRequest::query()->findOrFail($firstId)->status)->toBe('expired')
        ->and(SelfOrderRequest::query()->findOrFail($secondId)->status)->toBe('pending_confirmation')
        ->and(SelfOrderEvent::query()->where('self_order_request_id', $firstId)->where('event_type', 'request_expired')->count())->toBe(1);

    expect(Artisan::call('self-order:expire-pending'))->toBe(0)
        ->and(SelfOrderRequest::query()->findOrFail($firstId)->status)->toBe('expired')
        ->and(SelfOrderEvent::query()->where('self_order_request_id', $firstId)->where('event_type', 'request_expired')->count())->toBe(1);

    $this->flushHeaders();
});
