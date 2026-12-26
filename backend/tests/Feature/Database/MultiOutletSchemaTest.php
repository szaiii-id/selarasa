<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutlet;
use Database\Seeders\UserSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function assertMultiOutletMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        expect(true)->toBeTrue();

        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

describe('multi-outlet schema', function () {

    it('creates user_outlets with the expected constraints', function () {
        $outlet = Outlet::factory()->create();
        $user = User::factory()->create(['role' => Role::Cashier]);

        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
            'is_primary' => true,
        ]);

        expect(UserOutlet::query()->count())->toBe(1);
    });

    it('rejects duplicate user_outlet assignment', function () {
        $outlet = Outlet::factory()->create();
        $user = User::factory()->create(['role' => Role::Cashier]);

        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
        ]);

        assertMultiOutletMutationRejected(fn () => UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
        ]));
    });

    it('allows only one primary outlet per user', function () {
        $outletA = Outlet::factory()->create();
        $outletB = Outlet::factory()->create();
        $user = User::factory()->create(['role' => Role::Cashier]);

        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outletA->id,
            'is_primary' => true,
        ]);

        assertMultiOutletMutationRejected(fn () => UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outletB->id,
            'is_primary' => true,
        ]));
    });

    it('allows the same shift name in two different outlets', function () {
        $outletA = Outlet::factory()->create();
        $outletB = Outlet::factory()->create();

        Shift::factory()->create(['outlet_id' => $outletA->id, 'name' => 'Pagi']);
        Shift::factory()->create(['outlet_id' => $outletB->id, 'name' => 'Pagi']);

        expect(Shift::query()->where('name', 'Pagi')->count())->toBe(2);
    });

    it('rejects duplicate shift name within the same outlet', function () {
        $outlet = Outlet::factory()->create();

        Shift::factory()->create(['outlet_id' => $outlet->id, 'name' => 'Pagi']);

        assertMultiOutletMutationRejected(fn () => Shift::factory()->create([
            'outlet_id' => $outlet->id,
            'name' => 'Pagi',
        ]));
    });

    it('rejects outlet deletion when user_outlets exist (RESTRICT)', function () {
        $outlet = Outlet::factory()->create();
        $user = User::factory()->create(['role' => Role::Cashier]);

        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
        ]);

        assertMultiOutletMutationRejected(fn () => $outlet->delete());
    });

    it('rejects outlet deletion when shifts exist (RESTRICT)', function () {
        $outlet = Outlet::factory()->create();

        Shift::factory()->create(['outlet_id' => $outlet->id]);

        assertMultiOutletMutationRejected(fn () => $outlet->delete());
    });

    it('enforces version >= 0 on outlets and shifts', function () {
        $outlet = Outlet::factory()->create();

        assertMultiOutletMutationRejected(fn () => DB::table('outlets')->where('id', $outlet->id)->update(['version' => -1]));

        $shift = Shift::factory()->create(['outlet_id' => $outlet->id]);

        assertMultiOutletMutationRejected(fn () => DB::table('shifts')->where('id', $shift->id)->update(['version' => -1]));
    });

    it('grants hasOutletAccess to admins for any outlet', function () {
        $user = User::factory()->create(['role' => Role::Admin]);
        $outlet = Outlet::factory()->create();

        expect($user->hasOutletAccess($outlet->id))->toBeTrue();
    });

    it('grants hasOutletAccess only when assigned', function () {
        $outlet = Outlet::factory()->create();
        $user = User::factory()->create(['role' => Role::Cashier]);

        expect($user->hasOutletAccess($outlet->id))->toBeFalse();

        UserOutlet::factory()->create([
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
        ]);

        expect($user->fresh()->hasOutletAccess($outlet->id))->toBeTrue();
    });

    it('seeds user_outlets for non-admin demo accounts (UserSeeder)', function () {
        $this->seed(UserSeeder::class);

        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

        foreach (['manager', 'inventory', 'cashier', 'kitchen'] as $role) {
            $user = User::query()->where('role', $role)->firstOrFail();
            expect(
                UserOutlet::query()->where('user_id', $user->id)->where('outlet_id', $outletId)->exists()
            )->toBeTrue();
        }

        $admin = User::query()->where('role', 'admin')->firstOrFail();
        expect(UserOutlet::query()->where('user_id', $admin->id)->exists())->toBeFalse();
    });
});
