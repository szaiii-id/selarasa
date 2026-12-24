<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletSalesChannel;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->defaultChannel = SalesChannel::query()->where('is_default', true)->sole();

    $this->channel = SalesChannel::factory()->create();
    $this->config = OutletSalesChannel::factory()->create([
        'outlet_id' => $this->outlet->id,
        'sales_channel_id' => $this->channel->id,
        'is_active' => true,
        'commission_percent' => '0.00',
        'tax_rate_percent' => '0.00',
        'service_charge_rate_percent' => '0.00',
        'version' => 0,
    ]);

    $this->url = "/api/v1/backoffice/catalog/sales-channels/{$this->channel->id}/outlet-settings";
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('lets admin and manager read the outlet configuration', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.sales_channel_id', $this->channel->id)
            ->assertJsonPath('data.outlet_id', $this->outlet->id);
    })->with(['admin', 'manager']);

    it('forbids inventory from reading and writing', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->url)->assertForbidden();
        $this->putJson($this->url, ['expected_version' => 0])->assertForbidden();
    });

    it('keeps manager read-only', function () {
        Sanctum::actingAs($this->manager);

        $this->putJson($this->url, ['tax_rate_percent' => '11.00', 'expected_version' => 0])
            ->assertForbidden();
    });
});

// ==========================================
// SHOW
// ==========================================

describe('show', function () {
    it('returns 404 when the outlet has no configuration yet', function () {
        Sanctum::actingAs($this->admin);
        $bare = SalesChannel::factory()->create();

        $this->getJson("/api/v1/backoffice/catalog/sales-channels/{$bare->id}/outlet-settings")
            ->assertNotFound();
    });

    it('returns 404 for an unknown channel', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/catalog/sales-channels/999999/outlet-settings')
            ->assertNotFound();
    });
});

// ==========================================
// UPDATE
// ==========================================

describe('update', function () {
    it('updates the rates, flags and audit actor, then bumps the version', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, [
            'tax_rate_percent' => '11.00',
            'service_charge_rate_percent' => '5.00',
            'service_charge_taxable' => true,
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.tax_rate_percent', '11.00')
            ->assertJsonPath('data.service_charge_rate_percent', '5.00')
            ->assertJsonPath('data.service_charge_taxable', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by', (string) $this->admin->id);

        $this->assertDatabaseHas('outlet_sales_channels', [
            'id' => $this->config->id,
            'tax_rate_percent' => '11.00',
            'updated_by' => $this->admin->id,
        ]);
    });

    it('rejects a stale expected version', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, ['tax_rate_percent' => '11.00', 'expected_version' => 5])
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('rejects a non-zero expected version on the first write', function () {
        Sanctum::actingAs($this->admin);
        $bare = SalesChannel::factory()->create();

        $this->putJson("/api/v1/backoffice/catalog/sales-channels/{$bare->id}/outlet-settings", [
            'tax_rate_percent' => '11.00',
            'expected_version' => 3,
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('creates the configuration on the first explicit write', function () {
        Sanctum::actingAs($this->admin);
        $bare = SalesChannel::factory()->create();

        $this->putJson("/api/v1/backoffice/catalog/sales-channels/{$bare->id}/outlet-settings", [
            'is_active' => true,
            'commission_percent' => '20.00',
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.commission_percent', '20.00')
            ->assertJsonPath('data.version', 1);

        $this->assertDatabaseHas('outlet_sales_channels', [
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $bare->id,
            'is_active' => true,
            'commission_percent' => '20.00',
            'updated_by' => $this->admin->id,
        ]);
    });

    it('keeps the default channel open when the first write omits is_active', function () {
        Sanctum::actingAs($this->admin);
        OutletSalesChannel::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('sales_channel_id', $this->defaultChannel->id)
            ->delete();

        $this->putJson("/api/v1/backoffice/catalog/sales-channels/{$this->defaultChannel->id}/outlet-settings", [
            'tax_rate_percent' => '11.00',
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.tax_rate_percent', '11.00');
    });

    it('does not let a second client overwrite a just-created configuration', function () {
        Sanctum::actingAs($this->admin);
        $bare = SalesChannel::factory()->create();
        $url = "/api/v1/backoffice/catalog/sales-channels/{$bare->id}/outlet-settings";

        $this->putJson($url, ['tax_rate_percent' => '11.00', 'expected_version' => 0])->assertOk();

        $this->putJson($url, ['tax_rate_percent' => '22.00', 'expected_version' => 0])
            ->assertStatus(Response::HTTP_CONFLICT);

        $this->assertDatabaseHas('outlet_sales_channels', [
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $bare->id,
            'tax_rate_percent' => '11.00',
            'version' => 1,
        ]);
    });

    it('scopes reads and writes to the current outlet', function () {
        Sanctum::actingAs($this->admin);
        $bare = SalesChannel::factory()->create();
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $otherConfig = OutletSalesChannel::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'sales_channel_id' => $bare->id,
            'tax_rate_percent' => '99.00',
        ]);
        $url = "/api/v1/backoffice/catalog/sales-channels/{$bare->id}/outlet-settings";

        $this->getJson($url)->assertNotFound();

        $this->putJson($url, ['tax_rate_percent' => '11.00', 'expected_version' => 0])->assertOk();

        $this->assertDatabaseHas('outlet_sales_channels', [
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $bare->id,
            'tax_rate_percent' => '11.00',
        ]);
        expect($otherConfig->fresh()->tax_rate_percent)->toBe('99.00');
    });

    it('refuses to deactivate the default channel configuration', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/v1/backoffice/catalog/sales-channels/{$this->defaultChannel->id}/outlet-settings", [
            'is_active' => false,
            'expected_version' => 0,
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('validates rates and the expected version', function (array $payload, string $field) {
        Sanctum::actingAs($this->admin);

        $this->putJson($this->url, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'version required' => [['tax_rate_percent' => '11.00'], 'expected_version'],
        'commission below 100' => [['commission_percent' => '100.00', 'expected_version' => 0], 'commission_percent'],
        'commission precision' => [['commission_percent' => '99.999', 'expected_version' => 0], 'commission_percent'],
        'tax range' => [['tax_rate_percent' => '100.01', 'expected_version' => 0], 'tax_rate_percent'],
        'tax negative' => [['tax_rate_percent' => '-1', 'expected_version' => 0], 'tax_rate_percent'],
        'tax scientific notation' => [['tax_rate_percent' => '1e1', 'expected_version' => 0], 'tax_rate_percent'],
        'service charge range' => [['service_charge_rate_percent' => '100.01', 'expected_version' => 0], 'service_charge_rate_percent'],
    ]);
});
