<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));

    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();

    $this->url = '/api/v1/backoffice/payments/settings';

    $this->payload = fn (array $overrides = []): array => array_merge([
        'expected_version' => (int) $this->settings->version,
        'cash_rounding_mode' => 'nearest_100',
        'enabled_payment_methods' => ['cash', 'qris'],
        'require_reference_for_edc' => true,
        'require_reference_for_transfer' => false,
        'max_split_payments' => 3,
    ], $overrides);
});

describe('payment settings access', function () {

    it('lets admin and manager read', function () {
        foreach ([$this->admin, $this->manager] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($this->url)->assertOk()->assertJsonPath('data.cash_rounding_mode', 'none');
        }
    });

    it('denies inventory and cashier', function () {
        foreach ([$this->inventory, $this->cashier] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($this->url)->assertForbidden();
        }
    });

    it('lets only admin update', function () {
        Sanctum::actingAs($this->manager);
        $this->putJson($this->url, ($this->payload)())->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->putJson($this->url, ($this->payload)())
            ->assertOk()
            ->assertJsonPath('data.cash_rounding_mode', 'nearest_100')
            ->assertJsonPath('data.max_split_payments', 3)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by', $this->admin->id);
    });

    it('rejects a stale version', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ($this->payload)(['expected_version' => 99]))
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict');
    });

    it('refuses to disable cash', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ($this->payload)(['enabled_payment_methods' => ['qris']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enabled_payment_methods']);
    });

    it('validates the rounding mode and split limits', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ($this->payload)([
            'cash_rounding_mode' => 'nearest_50',
            'max_split_payments' => 11,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cash_rounding_mode', 'max_split_payments']);
    });

    it('configures dynamic gateway fields with versioning', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ($this->payload)([
            'gateway_enabled' => true,
            'gateway_provider' => 'midtrans',
            'credential_profile_key' => 'midtrans_default',
            'qris_mode' => 'both',
            'qris_expiry_seconds' => 600,
        ]))
            ->assertOk()
            ->assertJsonPath('data.gateway_enabled', true)
            ->assertJsonPath('data.gateway_provider', 'midtrans')
            ->assertJsonPath('data.credential_profile_key', 'midtrans_default')
            ->assertJsonPath('data.qris_mode', 'both')
            ->assertJsonPath('data.qris_expiry_seconds', 600)
            ->assertJsonPath('data.version', 1);

        // Disabling the gateway while still in dynamic_gateway mode is rejected.
        $this->putJson($this->url, ($this->payload)([
            'expected_version' => 1,
            'gateway_enabled' => false,
            'qris_mode' => 'dynamic_gateway',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['qris_mode']);
    });

    it('rejects mismatched profiles, incomplete gateway config and sandbox in production', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ($this->payload)([
            'gateway_enabled' => true,
            'gateway_provider' => 'sandbox',
            'credential_profile_key' => 'midtrans_default',
            'qris_mode' => 'manual_static',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['credential_profile_key']);

        $this->putJson($this->url, ($this->payload)([
            'gateway_enabled' => true,
            'gateway_provider' => 'midtrans',
            'credential_profile_key' => 'missing_profile',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['credential_profile_key']);

        $this->putJson($this->url, ($this->payload)([
            'gateway_enabled' => true,
            'gateway_provider' => 'midtrans',
            'credential_profile_key' => 'midtrans_default',
            'qris_mode' => 'dynamic_gateway',
            'enabled_payment_methods' => ['cash'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['qris_mode']);

        $this->putJson($this->url, ($this->payload)([
            'gateway_enabled' => false,
            'qris_mode' => 'manual_static',
            'qris_expiry_seconds' => 30,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['qris_expiry_seconds']);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->putJson($this->url, ($this->payload)([
                'gateway_enabled' => true,
                'gateway_provider' => 'sandbox',
                'credential_profile_key' => 'sandbox_default',
                'qris_mode' => 'manual_static',
            ]))->assertUnprocessable()->assertJsonPath('code', 'sandbox_forbidden_in_production');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    });
});
