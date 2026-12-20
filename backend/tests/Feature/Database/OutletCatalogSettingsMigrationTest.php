<?php

use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->migration = require database_path('migrations/2026_12_20_000011_create_outlet_catalog_settings_table.php');
});

describe('outlet_catalog_settings schema', function () {

    it('creates a valid setting through its factory', function () {
        $user = User::factory()->create();
        $setting = OutletCatalogSetting::factory()->create(['updated_by' => $user->id]);

        expect($setting->outlet)->toBeInstanceOf(Outlet::class)
            ->and($setting->updatedBy->is($user))->toBeTrue()
            ->and($setting->target_food_cost_percent)->toBe('35.00');
    });

    it('keeps at most one setting per outlet', function () {
        $setting = OutletCatalogSetting::factory()->create();

        expect(fn () => OutletCatalogSetting::factory()->create(['outlet_id' => $setting->outlet_id]))
            ->toThrow(QueryException::class);
    });

    it('rejects an out-of-range target food cost', function (string $percent) {
        expect(fn () => OutletCatalogSetting::factory()->create(['target_food_cost_percent' => $percent]))
            ->toThrow(QueryException::class);
    })->with(['0', '-1', '100.01']);

    it('accepts the boundary values', function (string $percent) {
        $setting = OutletCatalogSetting::factory()->create(['target_food_cost_percent' => $percent]);

        expect($setting->target_food_cost_percent)->toBe($percent === '100' ? '100.00' : $percent);
    })->with(['0.01', '100']);

    it('seeds the setting for the configured outlet instead of the first outlet', function () {
        $second = Outlet::factory()->create(['code' => 'OUTLET-02']);
        config()->set('outlet.default_code', 'OUTLET-02');

        $this->migration->down();
        $this->migration->up();

        $setting = OutletCatalogSetting::query()->sole();

        expect($setting->outlet_id)->toBe($second->id)
            ->and($setting->outlet_id)->not->toBe((int) Outlet::query()->orderBy('id')->value('id'))
            ->and($setting->target_food_cost_percent)->toBe('35.00');
    });

    it('rolls down cleanly and re-applies for the default outlet', function () {
        $defaultId = (int) Outlet::query()->where('code', config('outlet.default_code'))->value('id');

        $this->migration->down();

        expect(Schema::hasTable('outlet_catalog_settings'))->toBeFalse();

        $this->migration->up();

        expect(Schema::hasTable('outlet_catalog_settings'))->toBeTrue()
            ->and(OutletCatalogSetting::query()->where('outlet_id', $defaultId)->value('target_food_cost_percent'))
            ->toBe('35.00');
    });
});
