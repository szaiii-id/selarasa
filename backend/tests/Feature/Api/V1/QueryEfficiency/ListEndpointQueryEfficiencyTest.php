<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\CashierShiftHandover;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Count the SQL queries executed while the callback runs.
 */
function listEndpointQueryCount(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    return count(DB::getQueryLog());
}

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'query_efficiency_admin',
    ]);

    Sanctum::actingAs($this->admin);
});

describe('List endpoint query efficiency', function () {
    it('does not grow the query count with the number of users', function () {
        User::factory()->count(1)->create();

        $oneRow = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/users?per_page=100')->assertOk()
        );

        User::factory()->count(4)->create();

        $fiveRows = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/users?per_page=100')->assertOk()
        );

        expect($fiveRows)->toBe($oneRow)->toBeLessThanOrEqual(5);
    });

    it('does not grow the query count with the number of cashier shifts', function () {
        $shift = Shift::factory()->create();
        $cashier = User::factory()->create(['role' => Role::Cashier->value]);
        $manager = User::factory()->create(['role' => Role::Manager->value]);

        $createShift = function () use ($shift, $cashier, $manager): void {
            $cashierShift = CashierShift::factory()->create([
                'user_id' => $cashier->id,
                'shift_id' => $shift->id,
                'status' => CashierShift::STATUS_CLOSED,
                'closed_by_user_id' => $manager->id,
            ]);

            CashierShiftHandover::create([
                'cashier_shift_id' => $cashierShift->id,
                'from_user_id' => $cashier->id,
                'to_user_id' => $manager->id,
                'amount_counted' => 1000,
            ]);
        };

        $createShift();

        $oneRow = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=100')->assertOk()
        );

        foreach (range(1, 4) as $ignored) {
            $createShift();
        }

        $fiveRows = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=100')->assertOk()
        );

        expect($fiveRows)->toBe($oneRow)->toBeLessThanOrEqual(12);
    });

    it('does not grow the query count with the number of raw materials', function () {
        // Resolve the request-scoped outlet once so both measurements share
        // the same baseline (it is cached for the rest of the scope).
        app(OutletContext::class)->id();

        $category = RawMaterialCategory::factory()->create();

        RawMaterial::factory()->count(1)->create(['category_id' => $category->id]);

        $oneRow = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/inventory/materials?per_page=100')->assertOk()
        );

        RawMaterial::factory()->count(4)->create(['category_id' => $category->id]);

        $fiveRows = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/inventory/materials?per_page=100')->assertOk()
        );

        expect($fiveRows)->toBe($oneRow)->toBeLessThanOrEqual(6);
    });

    it('does not grow the query count with the number of stock movements', function () {
        // Resolve the request-scoped outlet once so both measurements share
        // the same baseline (it is cached for the rest of the scope).
        app(OutletContext::class)->id();

        $material = RawMaterial::factory()->create();

        StockMovement::factory()->count(1)->create([
            'raw_material_id' => $material->id,
            'user_id' => $this->admin->id,
        ]);

        $oneRow = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/inventory/movements?per_page=100')->assertOk()
        );

        StockMovement::factory()->count(4)->create([
            'raw_material_id' => $material->id,
            'user_id' => $this->admin->id,
        ]);

        $fiveRows = listEndpointQueryCount(
            fn () => $this->getJson('/api/v1/backoffice/inventory/movements?per_page=100')->assertOk()
        );

        expect($fiveRows)->toBe($oneRow)->toBeLessThanOrEqual(8);
    });
});
