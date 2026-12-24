<?php

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

function something()
{
    // ..
}

/**
 * Seed the per-outlet balance for a material created directly through its
 * factory. API stock reads only use outlet_ingredients; the legacy
 * raw_materials columns are a deprecated mirror and must not drive tests.
 */
function seedOutletBalance(
    RawMaterial $material,
    ?string $stock = null,
    ?string $minimum = null,
    ?int $outletId = null
): OutletIngredient {
    $outletId ??= (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

    return OutletIngredient::query()->create([
        'outlet_id' => $outletId,
        'raw_material_id' => $material->id,
        'stock_qty' => $stock ?? (string) $material->getRawOriginal('current_stock'),
        'minimum_stock' => $minimum ?? (string) $material->getRawOriginal('minimum_stock'),
        'wac_unit_cost' => '0',
        'inventory_value' => '0',
        'needs_cost_baseline' => false,
    ]);
}

// ==========================================
// CUSTOM HELPER FUNCTIONS
// ==========================================

/**
 * Post a stock movement with a fresh Idempotency-Key (now mandatory).
 * Tests that exercise replay/conflict pass their own header instead.
 */
function postMovement($test, array $payload, array $headers = [])
{
    $response = $test
        ->withHeaders(['Idempotency-Key' => 'test-'.Str::uuid()->toString(), ...$headers])
        ->postJson('/api/v1/backoffice/inventory/movements', $payload);

    // Headers persist on the test instance; do not leak this key into the next
    // request of the same test (some tests assert a missing header).
    $test->flushHeaders();

    return $response;
}

function callProtectedMethod($object, string $methodName, array $parameters = [])
{
    $reflection = new ReflectionClass($object);
    $method = $reflection->getMethod($methodName);
    $method->setAccessible(true);

    return $method->invokeArgs($object, $parameters);
}

function mockUserWithPin(string $pinCode)
{
    $user = Mockery::mock(User::class);
    $user->shouldReceive('getAttribute')
        ->with('pin_code')
        ->andReturn($pinCode)
        ->byDefault();

    return $user;
}

function mockCashierShift(array $attributes = [])
{
    $shift = Mockery::mock(CashierShift::class);

    foreach ($attributes as $key => $value) {
        $shift->shouldReceive('getAttribute')
            ->with($key)
            ->andReturn($value)
            ->byDefault();
    }

    $shift->shouldReceive('fresh')
        ->andReturnSelf()
        ->byDefault();

    return $shift;
}

function assignOutlet(\App\Models\User $user, \App\Models\Outlet|int|null $outlet = null, bool $isPrimary = true): \App\Models\User
{
    $outletId = $outlet instanceof \App\Models\Outlet
        ? $outlet->id
        : ($outlet ?? \App\Models\Outlet::query()->where('code', 'OUTLET-01')->value('id'));

    if ($outletId === null) {
        $outletId = \App\Models\Outlet::factory()->create(['code' => 'OUTLET-01'])->id;
    }

    \App\Models\UserOutlet::query()->firstOrCreate(
        ['user_id' => $user->id, 'outlet_id' => $outletId],
        ['is_primary' => $isPrimary]
    );

    return $user;
}
