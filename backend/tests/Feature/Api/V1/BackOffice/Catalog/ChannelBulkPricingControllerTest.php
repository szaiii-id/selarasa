<?php

use App\Enums\Role;
use App\Models\ChannelPriceBulkLog;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->target = SalesChannel::factory()->create(['code' => 'gofood_test']);
    $this->source = SalesChannel::factory()->create(['code' => 'dine_in_test']);

    $this->variant = ProductVariant::factory()->create();
    $this->outletVariant = OutletProductVariant::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'price' => '28000.00',
    ]);

    OutletVariantChannelPrice::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'sales_channel_id' => $this->source->id,
        'price' => '10000.00',
        'is_available_on_channel' => false,
        'unavailable_reason' => 'Sold out on source',
    ]);

    $this->url = "/api/v1/backoffice/catalog/sales-channels/{$this->target->id}/bulk-pricing";

    $this->payload = [
        'scope' => 'variants',
        'source_ref' => 'dine_in_test',
        'markup_type' => 'percent',
        'markup_value' => '10.00',
        'rounding_step' => 500,
        'rounding_mode' => 'up',
    ];
});

describe('authorization', function () {
    it('lets admin and manager simulate and execute', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->postJson("{$this->url}/simulate", $this->payload)->assertOk();

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Markup test'], [
            'Idempotency-Key' => (string) Str::uuid(),
        ])->assertOk();
    })->with(['admin', 'manager']);

    it('forbids inventory', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson("{$this->url}/simulate", $this->payload)->assertForbidden();
        $this->postJson($this->url, [...$this->payload, 'reason' => 'x'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden();
    });
});

describe('simulate', function () {
    it('previews the marked-up prices without writing anything', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("{$this->url}/simulate", $this->payload)->assertOk();

        expect($response->json('data.summary.variants.created'))->toBe(1)
            ->and($response->json('data.items.0.price'))->toBe('11000.00')
            ->and(OutletVariantChannelPrice::query()->where('sales_channel_id', $this->target->id)->count())->toBe(0)
            ->and(ChannelPriceBulkLog::query()->count())->toBe(0);
    });

    it('skips items without a source price', function () {
        Sanctum::actingAs($this->admin);
        OutletProductVariant::factory()->create(['outlet_id' => $this->outlet->id]);

        $response = $this->postJson("{$this->url}/simulate", $this->payload)->assertOk();

        expect($response->json('data.summary.variants.created'))->toBe(1)
            ->and($response->json('data.summary.variants.skipped'))->toBe(1);
    });

    it('validates the payload', function (array $payload, string $field) {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->url}/simulate", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        'scope required' => [['source_ref' => 'dine_in_test', 'markup_type' => 'percent', 'markup_value' => '10'], 'scope'],
        'markup type' => [['scope' => 'variants', 'source_ref' => 'dine_in_test', 'markup_type' => 'multiply', 'markup_value' => '10'], 'markup_type'],
        'markup precision' => [['scope' => 'variants', 'source_ref' => 'dine_in_test', 'markup_type' => 'percent', 'markup_value' => '1.001'], 'markup_value'],
        'rounding mode' => [['scope' => 'variants', 'source_ref' => 'dine_in_test', 'markup_type' => 'percent', 'markup_value' => '10', 'rounding_mode' => 'sideways'], 'rounding_mode'],
    ]);

    it('rejects an unknown source channel code', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->url}/simulate", [...$this->payload, 'source_ref' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_ref']);
    });

    it('rejects the target channel as its own source', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->url}/simulate", [...$this->payload, 'source_ref' => 'gofood_test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_ref']);
    });

    it('accepts a nominal markup above 1000', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("{$this->url}/simulate", [
            ...$this->payload,
            'markup_type' => 'nominal',
            'markup_value' => '2500.00',
            'rounding_step' => 0,
        ])->assertOk();

        expect($response->json('data.items.0.price'))->toBe('12500.00');
    });

    it('caps a percentage markup at 1000', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->url}/simulate", [...$this->payload, 'markup_value' => '1000.01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['markup_value']);
    });
});

describe('execute', function () {
    it('writes the prices, inherits source availability and records one audit row', function () {
        Sanctum::actingAs($this->manager);
        $key = (string) Str::uuid();

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Markup test'], ['Idempotency-Key' => $key])
            ->assertOk();

        $row = OutletVariantChannelPrice::query()
            ->where('sales_channel_id', $this->target->id)
            ->where('product_variant_id', $this->variant->id)
            ->sole();

        expect((string) $row->price)->toBe('11000.00')
            ->and($row->is_available_on_channel)->toBeFalse()
            ->and($row->unavailable_reason)->toBe('Sold out on source')
            ->and((int) $row->version)->toBe(1);

        $log = ChannelPriceBulkLog::query()->sole();
        expect($log->idempotency_key)->toBe($key)
            ->and($log->target_sales_channel_id)->toBe($this->target->id)
            ->and($log->executed_by)->toBe($this->manager->id)
            ->and($log->summary_json['summary']['variants']['created'])->toBe(1);
    });

    it('replays the stored summary for the same key and payload', function () {
        Sanctum::actingAs($this->admin);
        $key = (string) Str::uuid();
        $body = [...$this->payload, 'reason' => 'Markup test', 'markup_value' => '10'];

        $first = $this->postJson($this->url, $body, ['Idempotency-Key' => $key])->assertOk();
        $second = $this->postJson($this->url, [...$body, 'markup_value' => '10.00'], ['Idempotency-Key' => $key])->assertOk();

        // JSONB normalizes object key order, so compare by value.
        expect($second->json('data'))->toEqual($first->json('data'))
            ->and(ChannelPriceBulkLog::query()->count())->toBe(1)
            ->and(OutletVariantChannelPrice::query()->where('sales_channel_id', $this->target->id)->count())->toBe(1);
    });

    it('rejects the same key with a different payload', function () {
        Sanctum::actingAs($this->admin);
        $key = (string) Str::uuid();

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Markup test'], ['Idempotency-Key' => $key])->assertOk();

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Another reason'], ['Idempotency-Key' => $key])
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('requires a uuid Idempotency-Key and a reason', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Markup test'], ['Idempotency-Key' => 'not-a-uuid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);

        $this->postJson($this->url, $this->payload, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
    });

    it('does not overwrite the availability of an existing row', function () {
        Sanctum::actingAs($this->admin);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->target->id,
            'price' => '9000.00',
            'is_available_on_channel' => true,
            'unavailable_reason' => null,
        ]);

        $this->postJson($this->url, [...$this->payload, 'reason' => 'Markup test'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk();

        $row = OutletVariantChannelPrice::query()
            ->where('sales_channel_id', $this->target->id)
            ->where('product_variant_id', $this->variant->id)
            ->sole();

        expect((string) $row->price)->toBe('11000.00')
            ->and($row->is_available_on_channel)->toBeTrue()
            ->and((int) $row->version)->toBe(1);
    });

    it('skips an item whose marked-up price would overflow', function () {
        Sanctum::actingAs($this->admin);
        OutletVariantChannelPrice::query()
            ->where('sales_channel_id', $this->source->id)
            ->update(['price' => '9999999999999999.00']);

        $response = $this->postJson("{$this->url}/simulate", [
            ...$this->payload,
            'markup_type' => 'nominal',
            'markup_value' => '1.00',
            'rounding_step' => 0,
        ])->assertOk();

        expect($response->json('data.summary.variants.skipped'))->toBe(1)
            ->and($response->json('data.items.0.reason'))->toBe('price_out_of_range');
    });

    it('skips soft-deleted masters', function () {
        Sanctum::actingAs($this->admin);
        $this->variant->delete();

        $response = $this->postJson("{$this->url}/simulate", [
            ...$this->payload,
            'source_ref' => 'base',
            'rounding_step' => 0,
        ])->assertOk();

        expect($response->json('data.items'))->toBe([])
            ->and($response->json('data.summary.variants.created'))->toBe(0);
    });

    it('leaves an unchanged price row untouched', function () {
        Sanctum::actingAs($this->admin);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->target->id,
            'price' => '11000.00',
            'is_available_on_channel' => true,
            'unavailable_reason' => null,
            'version' => 0,
        ]);

        $response = $this->postJson(
            $this->url,
            [...$this->payload, 'reason' => 'Markup test'],
            ['Idempotency-Key' => (string) Str::uuid()],
        )->assertOk();

        expect($response->json('data.summary.variants.unchanged'))->toBe(1)
            ->and($response->json('data.summary.variants.updated'))->toBe(0);

        $this->assertDatabaseHas('outlet_variant_channel_prices', [
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->target->id,
            'price' => '11000.00',
            'is_available_on_channel' => true,
            'version' => 0,
        ]);
    });

    it('copies modifier option prices when the scope includes them', function () {
        Sanctum::actingAs($this->admin);
        $group = ModifierGroup::factory()->create();
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id]);

        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'price_delta' => '3000.00',
        ]);

        $response = $this->postJson(
            "{$this->url}/simulate",
            [...$this->payload, 'scope' => 'modifier_options', 'source_ref' => 'base', 'markup_type' => 'nominal', 'markup_value' => '500.00', 'rounding_step' => 0],
        )->assertOk();

        expect($response->json('data.summary.modifier_options.created'))->toBe(1)
            ->and($response->json('data.items.0.price'))->toBe('3500.00');
    });
});
