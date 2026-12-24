<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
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
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->channel = SalesChannel::factory()->create();

    $this->variant = ProductVariant::factory()->create(['default_price' => '28000.00']);
    $this->outletVariant = OutletProductVariant::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'price' => '28000.00',
    ]);

    $this->url = "/api/v1/backoffice/catalog/sales-channels/{$this->channel->id}/variant-prices";
});

describe('authorization', function () {
    it('lets admin and manager read and write prices', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url)->assertOk();

        $this->putJson("{$this->url}/{$this->variant->id}", [
            'price' => '35000.00',
            'expected_version' => 0,
        ])->assertOk();
    })->with(['admin', 'manager']);

    it('forbids inventory and cashier from every price endpoint', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url)->assertForbidden();
        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '1.00', 'expected_version' => 0])->assertForbidden();
        $this->patchJson("{$this->url}/{$this->variant->id}/availability", ['is_available_on_channel' => false, 'expected_version' => 0])->assertForbidden();
    })->with(['inventory', 'cashier']);

    it('rejects guests', function () {
        $this->getJson($this->url)->assertUnauthorized();
    });
});

describe('index', function () {
    it('lists outlet variants with their channel resolution', function () {
        Sanctum::actingAs($this->admin);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '35000.00',
        ]);
        $unpriced = ProductVariant::factory()->create();
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $unpriced->id,
        ]);

        $response = $this->getJson($this->url)->assertOk();

        $priced = collect($response->json('data'))->firstWhere('product_variant_id', $this->variant->id);
        $missing = collect($response->json('data'))->firstWhere('product_variant_id', $unpriced->id);

        expect($response->json('data'))->toHaveCount(2)
            ->and($priced['channel_price'])->toBe('35000.00')
            ->and($priced['status'])->toBe('available')
            ->and($missing['channel_price'])->toBeNull()
            ->and($missing['status'])->toBe('channel_price_missing');
    });

    it('hides an outlet row whose variant was soft deleted', function () {
        Sanctum::actingAs($this->admin);
        $this->variant->delete();

        expect($this->getJson($this->url)->assertOk()->json('data'))->toHaveCount(0);
    });

    it('does not report an unavailable outlet item as price_missing', function () {
        Sanctum::actingAs($this->admin);
        $this->outletVariant->update(['is_available' => false, 'unavailable_reason' => 'Out of stock']);

        expect($this->getJson("{$this->url}?availability=price_missing")->assertOk()->json('data'))->toHaveCount(0)
            ->and($this->getJson("{$this->url}?availability=unavailable")->assertOk()->json('data'))->toHaveCount(1);
    });

    it('filters by product, search and availability', function () {
        Sanctum::actingAs($this->admin);
        OutletVariantChannelPrice::factory()->unavailable('Sold out')->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $byProduct = $this->getJson("{$this->url}?product_id={$this->variant->product_id}")->assertOk();
        $bySearch = $this->getJson("{$this->url}?search={$this->variant->sku}")->assertOk();
        $unavailable = $this->getJson("{$this->url}?availability=unavailable")->assertOk();

        expect($byProduct->json('data'))->toHaveCount(1)
            ->and($bySearch->json('data'))->toHaveCount(1)
            ->and($unavailable->json('data.0.status'))->toBe('unavailable');
    });
});

describe('update price', function () {
    it('creates the channel row at version 1 and mirrors outlet availability', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/{$this->variant->id}", [
            'price' => '35000.00',
            'expected_version' => 0,
        ])->assertOk()
            ->assertJsonPath('data.price', '35000.00')
            ->assertJsonPath('data.is_available_on_channel', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by', (string) $this->admin->id);
    });

    it('does not let a second client overwrite a just-created row', function () {
        Sanctum::actingAs($this->admin);
        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '35000.00', 'expected_version' => 0])->assertOk();

        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '99000.00', 'expected_version' => 0])
            ->assertStatus(Response::HTTP_CONFLICT);

        $this->assertDatabaseHas('outlet_variant_channel_prices', [
            'product_variant_id' => $this->variant->id,
            'price' => '35000.00',
            'version' => 1,
        ]);
    });

    it('updates an existing row with the matching version', function () {
        Sanctum::actingAs($this->admin);
        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '35000.00', 'expected_version' => 0])->assertOk();

        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '36000.00', 'expected_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.price', '36000.00')
            ->assertJsonPath('data.version', 2);
    });

    it('validates the price payload', function (array $payload, string $field) {
        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->url}/{$this->variant->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'price required' => [['expected_version' => 0], 'price'],
        'negative' => [['price' => '-1', 'expected_version' => 0], 'price'],
        'three decimals' => [['price' => '100.001', 'expected_version' => 0], 'price'],
        'version required' => [['price' => '100.00'], 'expected_version'],
    ]);

    it('returns 404 when the variant is not assigned to the outlet', function () {
        Sanctum::actingAs($this->admin);
        $foreign = ProductVariant::factory()->create();

        $this->putJson("{$this->url}/{$foreign->id}", ['price' => '100.00', 'expected_version' => 0])
            ->assertNotFound();
    });
});

describe('update availability', function () {
    it('patches availability and clears the reason when available again', function () {
        Sanctum::actingAs($this->manager);
        $this->putJson("{$this->url}/{$this->variant->id}", ['price' => '35000.00', 'expected_version' => 0])->assertOk();

        $this->patchJson("{$this->url}/{$this->variant->id}/availability", [
            'is_available_on_channel' => false,
            'unavailable_reason' => 'Sold out on this channel',
            'expected_version' => 1,
        ])->assertOk()
            ->assertJsonPath('data.is_available_on_channel', false)
            ->assertJsonPath('data.unavailable_reason', 'Sold out on this channel')
            ->assertJsonPath('data.version', 2);

        $this->patchJson("{$this->url}/{$this->variant->id}/availability", [
            'is_available_on_channel' => true,
            'unavailable_reason' => 'stale reason',
            'expected_version' => 2,
        ])->assertOk()
            ->assertJsonPath('data.is_available_on_channel', true)
            ->assertJsonPath('data.unavailable_reason', null);
    });

    it('returns 404 when the channel row does not exist yet', function () {
        Sanctum::actingAs($this->admin);

        $this->patchJson("{$this->url}/{$this->variant->id}/availability", [
            'is_available_on_channel' => false,
            'expected_version' => 0,
        ])->assertNotFound();
    });
});
