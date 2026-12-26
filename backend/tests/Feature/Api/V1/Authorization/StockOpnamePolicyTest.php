<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->users = [
        'admin' => User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]),
        'manager' => User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]),
        'inventory' => User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]),
        'cashier' => User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]),
    ];

    $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

    $this->opname = StockOpname::query()->create([
        'outlet_id' => $outletId,
        'opname_number' => 'OPN-POLICY-0001',
        'scope_type' => StockOpname::SCOPE_FULL,
        'status' => StockOpname::STATUS_DRAFT,
        'created_by' => $this->users['admin']->id,
    ]);
});

describe('stock opname policy', function () {

    it('grants the full lifecycle to admin and manager', function () {
        $abilities = [
            'viewAny' => true,
            'view' => true,
            'create' => true,
            'update' => true,
            'start' => true,
            'submit' => true,
            'approve' => true,
            'reject' => true,
            'cancel' => true,
        ];

        foreach (['admin', 'manager'] as $role) {
            $user = $this->users[$role];

            foreach ($abilities as $ability => $expected) {
                $allowed = in_array($ability, ['viewAny', 'create'], true)
                    ? Gate::forUser($user)->allows($ability, StockOpname::class)
                    : Gate::forUser($user)->allows($ability, $this->opname);

                expect($allowed)->toBe($expected, "{$role} {$ability}");
            }
        }
    });

    it('lets inventory view, create, start, edit and submit without approving', function () {
        $user = $this->users['inventory'];

        foreach (['viewAny', 'create'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, StockOpname::class))->toBeTrue($ability);
        }

        foreach (['view', 'update', 'start', 'submit'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, $this->opname))->toBeTrue($ability);
        }

        foreach (['approve', 'reject', 'cancel'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, $this->opname))->toBeFalse($ability);
        }
    });

    it('denies every action to cashier', function () {
        $user = $this->users['cashier'];

        foreach (['viewAny', 'create'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, StockOpname::class))->toBeFalse($ability);
        }

        foreach (['view', 'update', 'start', 'submit', 'approve', 'reject', 'cancel'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, $this->opname))->toBeFalse($ability);
        }
    });
});
