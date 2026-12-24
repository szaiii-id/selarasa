<?php

use App\Enums\Role;
use App\Models\ChannelPriceBulkLog;
use App\Models\Outlet;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->url = '/api/v1/backoffice/catalog/sales-channels';

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->defaultChannel = SalesChannel::query()->where('is_default', true)->sole();
});

// ==========================================
// AUTHORIZATION
// ==========================================

describe('authorization', function () {
    it('lets admin and manager read channels', function (string $role) {
        Sanctum::actingAs($this->{$role});
        $channel = SalesChannel::factory()->create();

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);

        $this->getJson("{$this->url}/{$channel->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $channel->id);
    })->with(['admin', 'manager']);

    it('forbids inventory from every channel endpoint', function () {
        Sanctum::actingAs($this->inventory);
        $channel = SalesChannel::factory()->create();

        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$channel->id}")->assertForbidden();
        $this->postJson($this->url, ['code' => 'inv_chan', 'name' => 'Inv', 'channel_type' => 'direct'])->assertForbidden();
        $this->putJson("{$this->url}/{$channel->id}", ['name' => 'X', 'expected_version' => 0])->assertForbidden();
        $this->deleteJson("{$this->url}/{$channel->id}")->assertForbidden();
        $this->getJson("{$this->url}/{$channel->id}/outlet-settings")->assertForbidden();
        $this->putJson("{$this->url}/{$channel->id}/outlet-settings", ['expected_version' => 0])->assertForbidden();
    });

    it('rejects guests and cashiers', function () {
        $channel = SalesChannel::factory()->create();

        $this->getJson($this->url)->assertUnauthorized();

        Sanctum::actingAs($this->cashier);

        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$channel->id}")->assertForbidden();
    });

    it('keeps manager read-only', function () {
        Sanctum::actingAs($this->manager);
        $channel = SalesChannel::factory()->create();

        $this->postJson($this->url, ['code' => 'mgr_chan', 'name' => 'Mgr', 'channel_type' => 'direct'])
            ->assertForbidden();
        $this->putJson("{$this->url}/{$channel->id}", ['name' => 'X', 'expected_version' => 0])
            ->assertForbidden();
        $this->deleteJson("{$this->url}/{$channel->id}")->assertForbidden();
        $this->putJson("{$this->url}/{$channel->id}/outlet-settings", ['tax_rate_percent' => '11.00', 'expected_version' => 0])
            ->assertForbidden();
    });
});

// ==========================================
// INDEX & SHOW
// ==========================================

describe('index', function () {
    it('returns a paginated list ordered for display', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson($this->url)->assertOk();

        expect($response->json('data'))->toHaveCount(6)
            ->and($response->json('data.0.code'))->toBe('dine_in')
            ->and($response->json('meta.total'))->toBe(6);
    });

    it('returns the whole list when all=true', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson("{$this->url}?all=true")->assertOk();

        expect($response->json('data'))->toHaveCount(6)
            ->and($response->json('meta'))->toBeNull();
    });

    it('filters by search, active state and channel type', function () {
        Sanctum::actingAs($this->admin);
        SalesChannel::factory()->inactive()->create(['code' => 'closed_chan']);

        $search = $this->getJson("{$this->url}?search=gofood")->assertOk();
        $inactive = $this->getJson("{$this->url}?is_active=false")->assertOk();
        $active = $this->getJson("{$this->url}?is_active=true")->assertOk();
        $type = $this->getJson("{$this->url}?channel_type=aggregator")->assertOk();

        expect($search->json('data'))->toHaveCount(1)
            ->and($search->json('data.0.code'))->toBe('gofood')
            ->and($inactive->json('data'))->toHaveCount(1)
            ->and($inactive->json('data.0.code'))->toBe('closed_chan')
            ->and($active->json('data'))->toHaveCount(6)
            ->and($type->json('data'))->toHaveCount(3);
    });
});

describe('show', function () {
    it('serializes only the current outlet configuration', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        OutletSalesChannel::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $channel->id,
            'tax_rate_percent' => '11.00',
        ]);
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        OutletSalesChannel::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'sales_channel_id' => $channel->id,
            'tax_rate_percent' => '99.00',
        ]);

        $this->getJson("{$this->url}/{$channel->id}")
            ->assertOk()
            ->assertJsonPath('data.outlet_setting.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.outlet_setting.tax_rate_percent', '11.00');
    });

    it('serializes only the current outlet configuration in the list', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create(['code' => 'scoped_chan']);

        OutletSalesChannel::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $channel->id,
            'tax_rate_percent' => '11.00',
        ]);
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        OutletSalesChannel::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'sales_channel_id' => $channel->id,
            'tax_rate_percent' => '99.00',
        ]);

        $row = collect($this->getJson("{$this->url}?all=true")->assertOk()->json('data'))
            ->firstWhere('code', 'scoped_chan');

        expect($row['outlet_setting']['tax_rate_percent'])->toBe('11.00')
            ->and($row['outlet_setting']['outlet_id'])->toBe($this->outlet->id);
    });

    it('returns 404 for an unknown or non-numeric channel', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->url}/999999")->assertNotFound();
        $this->getJson("{$this->url}/abc")->assertNotFound();
    });
});

// ==========================================
// STORE
// ==========================================

describe('store', function () {
    it('creates a channel and its inactive zero-rate outlet configuration', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson($this->url, [
            'code' => 'tiktok_food',
            'name' => 'TikTok Food',
            'channel_type' => 'aggregator',
            'sort_order' => 5,
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'tiktok_food')
            ->assertJsonPath('data.is_default', false);

        $id = $response->json('data.id');

        $this->assertDatabaseHas('sales_channels', ['id' => $id, 'is_default' => false]);
        $this->assertDatabaseHas('outlet_sales_channels', [
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $id,
            'is_active' => false,
            'commission_percent' => '0.00',
            'tax_rate_percent' => '0.00',
            'service_charge_rate_percent' => '0.00',
        ]);
    });

    it('ignores is_default sent by the client', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'code' => 'sneaky_chan',
            'name' => 'Sneaky',
            'channel_type' => 'direct',
            'is_default' => true,
        ])->assertCreated()
            ->assertJsonPath('data.is_default', false);
    });

    it('rejects a duplicate code, including a retired one', function () {
        Sanctum::actingAs($this->admin);
        SalesChannel::factory()->create(['code' => 'retired_chan'])->delete();

        $this->postJson($this->url, [
            'code' => 'retired_chan',
            'name' => 'Again',
            'channel_type' => 'direct',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    });

    it('validates the channel payload', function (array $payload, string $field) {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'code required' => [['name' => 'X', 'channel_type' => 'direct'], 'code'],
        'code format' => [['code' => 'Bad-Code', 'name' => 'X', 'channel_type' => 'direct'], 'code'],
        'name required' => [['code' => 'ok_code', 'channel_type' => 'direct'], 'name'],
        'type whitelist' => [['code' => 'ok_code', 'name' => 'X', 'channel_type' => 'marketplace'], 'channel_type'],
    ]);
});

// ==========================================
// UPDATE
// ==========================================

describe('update', function () {
    it('updates a channel and increments its version', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create(['name' => 'Old']);

        $this->putJson("{$this->url}/{$channel->id}", [
            'name' => 'New',
            'sort_order' => 3,
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.name', 'New')
            ->assertJsonPath('data.version', 1);
    });

    it('rejects a stale expected version', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        $this->putJson("{$this->url}/{$channel->id}", [
            'name' => 'New',
            'expected_version' => 7,
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('requires expected_version', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        $this->putJson("{$this->url}/{$channel->id}", ['name' => 'New'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version']);
    });

    it('rejects immutable fields instead of ignoring them', function (string $field, mixed $value) {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        $this->putJson("{$this->url}/{$channel->id}", [$field => $value, 'expected_version' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        ['code', 'other_code'],
        ['channel_type', 'aggregator'],
        ['is_default', true],
    ]);

    it('refuses to deactivate the default channel', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/{$this->defaultChannel->id}", [
            'is_active' => false,
            'expected_version' => 0,
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('rejects a blank name', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        $this->putJson("{$this->url}/{$channel->id}", ['name' => '   ', 'expected_version' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    });

    it('returns 404 for an unknown channel', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/999999", ['name' => 'X', 'expected_version' => 0])
            ->assertNotFound();
    });
});

// ==========================================
// DESTROY
// ==========================================

describe('destroy', function () {
    it('deletes an API-created channel even though it seeded an outlet configuration', function () {
        Sanctum::actingAs($this->admin);

        $id = $this->postJson($this->url, [
            'code' => 'temporary_chan',
            'name' => 'Temporary',
            'channel_type' => 'direct',
        ])->assertCreated()->json('data.id');

        $this->deleteJson("{$this->url}/{$id}")->assertOk();

        $this->assertSoftDeleted('sales_channels', ['id' => $id]);
    });

    it('soft deletes an unused channel', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        $this->deleteJson("{$this->url}/{$channel->id}")->assertOk();

        $this->assertSoftDeleted('sales_channels', ['id' => $channel->id]);
    });

    it('refuses to delete the default channel', function () {
        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->url}/{$this->defaultChannel->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to delete a channel that still has price rows', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $channel->id,
        ]);

        $this->deleteJson("{$this->url}/{$channel->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to delete a channel that still has modifier price rows', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $channel->id,
        ]);

        $this->deleteJson("{$this->url}/{$channel->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to delete a channel that still has bulk pricing logs', function () {
        Sanctum::actingAs($this->admin);
        $channel = SalesChannel::factory()->create();

        ChannelPriceBulkLog::factory()->create(['target_sales_channel_id' => $channel->id]);

        $this->deleteJson("{$this->url}/{$channel->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });
});
