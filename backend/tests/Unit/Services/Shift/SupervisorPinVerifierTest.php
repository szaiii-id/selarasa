<?php

use App\Enums\Role;
use App\Exceptions\InvalidSupervisorCredentialsException;
use App\Exceptions\SupervisorApprovalRequiredException;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\Shift\SupervisorPinVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->verifier = app(SupervisorPinVerifier::class);

    $outlet = Outlet::query()->firstOrCreate(
        ['code' => 'OUTLET-01'],
        ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]
    );
    $this->outletId = $outlet->id;

    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'pin_code' => Hash::make('123456'),
        'is_active' => true,
    ]);

    UserOutlet::factory()->create([
        'user_id' => $this->manager->id,
        'outlet_id' => $outlet->id,
        'is_primary' => true,
    ]);
});

describe('SupervisorPinVerifier', function () {

    it('accepts an active supervisor with the right pin', function () {
        $user = $this->verifier->verify($this->manager->username, '123456', $this->outletId);

        expect($user->id)->toBe($this->manager->id);
    });

    it('rejects non-supervisor roles even with a valid pin', function (Role $role) {
        $user = User::factory()->create([
            'role' => $role->value,
            'pin_code' => Hash::make('123456'),
            'is_active' => true,
        ]);

        $this->verifier->verify($user->username, '123456', $this->outletId);
    })->with([Role::Cashier, Role::Inventory])->throws(InvalidSupervisorCredentialsException::class);

    it('rejects a wrong pin, an unknown user and an inactive supervisor identically', function () {
        $inactive = User::factory()->create([
            'role' => Role::Admin->value,
            'pin_code' => Hash::make('123456'),
            'is_active' => false,
        ]);

        foreach ([
            [$this->manager->username, '000000'],
            ['does-not-exist', '123456'],
            [$inactive->username, '123456'],
        ] as [$username, $pin]) {
            try {
                $this->verifier->verify($username, $pin, $this->outletId);
                $this->fail('Expected InvalidSupervisorCredentialsException.');
            } catch (InvalidSupervisorCredentialsException $exception) {
                expect($exception->getMessage())->toBe('Invalid supervisor credentials.');
            }
        }
    });

    it('requires credentials when they are missing', function () {
        $this->verifier->verify(null, null, $this->outletId);
    })->throws(SupervisorApprovalRequiredException::class);
});
