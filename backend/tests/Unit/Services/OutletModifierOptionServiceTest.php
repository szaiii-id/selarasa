<?php

use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Services\OutletModifierOptionService;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('OutletModifierOptionService', function () {

    it('seeds the current outlet row from the option template', function () {
        $option = ModifierOption::factory()->create(['default_price_delta' => '5000.00']);
        $outlet = app(OutletContext::class)->outlet();

        $setting = app(OutletModifierOptionService::class)->seedForOption($option);

        expect($setting->outlet_id)->toBe($outlet->id)
            ->and($setting->modifier_option_id)->toBe($option->id)
            ->and($setting->price_delta)->toBe('5000.00')
            ->and($setting->is_available)->toBeTrue()
            ->and($setting->unavailable_reason)->toBeNull();
    });

    it('is idempotent and preserves an existing outlet price', function () {
        $option = ModifierOption::factory()->create(['default_price_delta' => '5000.00']);
        $outlet = app(OutletContext::class)->outlet();
        $service = app(OutletModifierOptionService::class);

        $first = $service->seedForOption($option);

        OutletModifierOption::query()
            ->whereKey($first->id)
            ->update(['price_delta' => '7500.00']);

        $second = $service->seedForOption($option);

        expect($second->id)->toBe($first->id)
            ->and($second->price_delta)->toBe('7500.00')
            ->and(OutletModifierOption::query()
                ->where('outlet_id', $outlet->id)
                ->where('modifier_option_id', $option->id)
                ->count())->toBe(1);
    });

    it('seeds for the resolver outlet instead of the first outlet', function () {
        $defaultOutlet = app(OutletContext::class)->outlet();
        $secondOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        config()->set('outlet.default_code', 'OUTLET-02');
        app()->forgetScopedInstances();

        $option = ModifierOption::factory()->create(['default_price_delta' => '3000.00']);
        $setting = app(OutletModifierOptionService::class)->seedForOption($option);

        expect($setting->outlet_id)->toBe($secondOutlet->id)
            ->and(OutletModifierOption::query()
                ->where('outlet_id', $defaultOutlet->id)
                ->where('modifier_option_id', $option->id)
                ->exists())->toBeFalse()
            ->and(OutletModifierOption::query()
                ->where('modifier_option_id', $option->id)
                ->count())->toBe(1);
    });
});
