<?php

use App\Models\Outlet;
use App\Services\Order\OrderNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('OrderNumberService', function () {

    it('increments the sequence for the outlet and business date', function () {
        $outlet = Outlet::factory()->create(['code' => 'OUTLET-09', 'timezone' => 'Asia/Jakarta']);
        $service = app(OrderNumberService::class);

        $first = $service->next($outlet);
        $second = $service->next($outlet);

        $today = now('Asia/Jakarta')->format('Ymd');

        expect($first)->toBe("ORD-OUTLET-09-{$today}-0001")
            ->and($second)->toBe("ORD-OUTLET-09-{$today}-0002");
    });

    it('keeps a separate sequence per outlet', function () {
        $outletA = Outlet::factory()->create(['code' => 'OUTLET-10']);
        $outletB = Outlet::factory()->create(['code' => 'OUTLET-11']);
        $service = app(OrderNumberService::class);

        $service->next($outletA);

        expect($service->next($outletB))->toEndWith('-0001')
            ->and($service->next($outletA))->toEndWith('-0002');
    });

    it('uses the outlet timezone for the business date', function () {
        $outlet = Outlet::factory()->create(['code' => 'OUTLET-12', 'timezone' => 'Asia/Jayapura']);
        $service = app(OrderNumberService::class);

        expect($service->next($outlet))->toContain(now('Asia/Jayapura')->format('Ymd'));
    });
});
