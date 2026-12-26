<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('Role enum', function () {
    it('has the expected backed values', function () {
        expect(Role::Admin->value)->toBe('admin')
            ->and(Role::Manager->value)->toBe('manager')
            ->and(Role::Inventory->value)->toBe('inventory')
            ->and(Role::Cashier->value)->toBe('cashier')
            ->and(Role::Kitchen->value)->toBe('kitchen');
    });

    it('returns all values', function () {
        expect(Role::values())->toBe([
            Role::Admin->value,
            Role::Manager->value,
            Role::Inventory->value,
            Role::Cashier->value,
            Role::Kitchen->value,
        ]);
    });

    it('identifies back office roles', function () {
        expect(Role::Admin->isBackOffice())->toBeTrue()
            ->and(Role::Manager->isBackOffice())->toBeTrue()
            ->and(Role::Inventory->isBackOffice())->toBeTrue()
            ->and(Role::Cashier->isBackOffice())->toBeFalse()
            ->and(Role::Kitchen->isBackOffice())->toBeFalse();
    });
});

describe('User role cast', function () {
    it('casts role to Role enum', function () {
        $user = User::factory()->create(['role' => Role::Admin->value]);

        expect($user->fresh()->role)->toBeInstanceOf(Role::class)
            ->and($user->fresh()->role)->toBe(Role::Admin)
            ->and($user->fresh()->role->value)->toBe(Role::Admin->value);
    });
});
