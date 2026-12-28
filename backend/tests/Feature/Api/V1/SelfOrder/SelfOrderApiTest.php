<?php

use App\Models\DiningTable;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use App\Models\TableQrToken;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SelfOrderApiWorld;

uses(RefreshDatabase::class, SelfOrderApiWorld::class);

beforeEach(function () {
    $this->setUpSelfOrderWorld();
});

describe('back office QR management and settings', function () {

    it('generates a token once as hash and revokes the previous token on regenerate', function () {
        Sanctum::actingAs($this->admin);

        $res = $this->postJson("/api/v1/backoffice/self-order/tables/{$this->table->id}/qr")->assertCreated();
        $token = (string) $res->json('data.token');
        $url = (string) $res->json('data.public_url');

        expect($token)->toHaveLength(64)
            ->and($url)->toBe('https://pos.example.test/order/'.$token)
            ->and($this->publicTokenExists($token))->toBeTrue()
            ->and(TableQrToken::query()->where('token_hash', $token)->exists())->toBeFalse();

        $old = TableQrToken::query()
            ->where('status', TableQrToken::STATUS_ACTIVE)
            ->where('dining_table_id', $this->table->id)
            ->firstOrFail();

        $this->postJson("/api/v1/backoffice/self-order/tables/{$this->table->id}/qr")->assertCreated();

        expect($old->fresh()->status)->toBe(TableQrToken::STATUS_REVOKED)
            ->and($old->fresh()->revoked_reason)->toBe('regenerated')
            ->and(TableQrToken::query()->where('dining_table_id', $this->table->id)->where('status', 'active')->count())->toBe(1);

        $this->postJson("/api/v1/backoffice/self-order/tables/{$this->table->id}/qr/revoke", ['reason' => 'QR disalahgunakan'])
            ->assertOk()
            ->assertJsonPath('data.qr_status', 'revoked');

        expect(TableQrToken::query()->where('dining_table_id', $this->table->id)->where('status', 'active')->count())->toBe(0);

        $this->postJson("/api/v1/backoffice/self-order/tables/{$this->table->id}/qr/revoke")->assertStatus(409);
        $this->flushHeaders();
    });

    it('rejects deleting or mutating identity columns of table QR tokens at the database level', function () {
        $token = TableQrToken::query()->firstOrFail();

        expect(fn () => DB::table('table_qr_tokens')->where('id', $token->id)->delete())
            ->toThrow(QueryException::class);

        expect(fn () => DB::table('table_qr_tokens')->where('id', $token->id)->update(['token_hash' => str_repeat('a', 64)]))
            ->toThrow(QueryException::class);
    });

    it('lets admin read/write, manager read-only, inventory forbidden, and rejects require_confirmation false', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/self-order/tables')
            ->assertOk()
            ->assertJsonPath('data.0.table_id', $this->table->id)
            ->assertJsonPath('data.0.qr_status', 'active');

        $payload = [
            'expected_version' => 0,
            'self_order_enabled' => true,
            'self_order_require_confirmation' => true,
            'self_order_sales_channel_id' => $this->channel->id,
            'max_pending_per_table' => 4,
            'max_items_per_request' => 40,
            'request_ttl_minutes' => 45,
        ];

        $this->putJson('/api/v1/backoffice/self-order/settings', $payload)
            ->assertOk()
            ->assertJsonPath('data.max_pending_per_table', 4)
            ->assertJsonPath('data.version', 1);

        $this->putJson('/api/v1/backoffice/self-order/settings', [...$payload, 'expected_version' => 1, 'self_order_require_confirmation' => false])
            ->assertUnprocessable();

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/backoffice/self-order/settings')->assertOk();
        $this->putJson('/api/v1/backoffice/self-order/settings', [...$payload, 'expected_version' => 1])->assertForbidden();

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/self-order/tables')->assertForbidden();
        $this->getJson('/api/v1/backoffice/self-order/requests')->assertForbidden();
        $this->flushHeaders();
    });

    it('returns disabled POS queue payload when self order is off', function () {
        $this->selfOrderSetting->update(['self_order_enabled' => false]);
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/pos/self-orders')
            ->assertOk()
            ->assertExactJson(['enabled' => false, 'data' => [], 'pending_count' => 0]);
    });
});

describe('public self-order menu and submission', function () {

    it('serves only available channel products with public refs and no internal ids or sensitive fields', function () {
        $group = ModifierGroup::factory()->required()->create();
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id]);
        DB::table('product_modifier_groups')->insert([
            'product_id' => $this->product->id,
            'modifier_group_id' => $group->id,
            'min_select_override' => 1,
            'max_select_override' => 1,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'price_delta' => '2000.00',
        ]);
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'sales_channel_id' => $this->channel->id,
            'price_delta' => '3000.00',
        ]);

        $res = $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/menu')->assertOk();

        expect($res->headers->get('Cache-Control'))->toContain('no-store')
            ->and($res->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
            ->and($res->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($res->json('data.outlet.display_name'))->toBe('Outlet Utama')
            ->and($res->json('data.table_label'))->toBe('Meja A01')
            ->and($res->json('data.is_accepting_orders'))->toBeTrue()
            ->and($res->json('data.products.0.product_ref'))->toBe($this->product->public_id)
            ->and($res->json('data.products.0.variants.0.variant_ref'))->toBe($this->variant->public_id)
            ->and($res->json('data.products.0.variants.0.price'))->toBe('25000.00')
            ->and($res->json('data.products.0.variants.0.modifier_groups.0.modifier_group_ref'))->toBe($group->public_id)
            ->and($res->json('data.products.0.variants.0.modifier_groups.0.options.0.modifier_ref'))->toBe($option->public_id);

        $forbidden = $this->sensitiveKeysIn($res->json('data'), ['id', 'product_id', 'variant_id', 'modifier_group_id', 'modifier_option_id', 'hpp', 'unit_hpp', 'stock_qty']);
        expect($forbidden)->toBe([]);
    });

    it('rejects a revoked token generically and hides the page when disabled', function () {
        app(TableQrService::class)->revoke((int) $this->outlet->id, (int) $this->table->id, null, $this->admin);

        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/menu')
            ->assertNotFound()
            ->assertJsonPath('code', 'table_qr_not_found')
            ->assertJsonMissing(['Outlet Utama']);

        $newToken = $this->issueQr();
        $this->selfOrderSetting->update(['self_order_enabled' => false]);

        $this->getJson('/api/v1/public/self-order/'.$newToken.'/menu')
            ->assertForbidden()
            ->assertJsonPath('code', 'self_order_disabled');
    });

    it('submits a staged request, stores only hashes, replays 200 with same token and rejects changed payload', function () {
        $key = (string) Str::uuid();

        $first = $this->submitPublic(key: $key)->assertCreated();
        $requestCode = $first->json('data.request.request_code');
        $tracking = $first->json('data.tracking_token');

        expect($requestCode)->toStartWith('SO-'.now('Asia/Makassar')->format('Ymd').'-')
            ->and($tracking)->toHaveLength(64)
            ->and($first->json('data.request.status'))->toBe('pending_confirmation')
            ->and($first->json('data.request.estimated_total'))->toBe('25000.00')
            ->and(SelfOrderRequest::query()->count())->toBe(1)
            ->and(SelfOrderRequest::query()->firstOrFail()->tracking_token_hash)->toBe(hash('sha256', $tracking))
            ->and(SelfOrderRequest::query()->firstOrFail()->tracking_token_hash)->not->toBe($tracking)
            ->and(OpenBill::query()->count())->toBe(0);

        $replay = $this->submitPublic(key: $key)->assertOk();
        expect($replay->json('data.tracking_token'))->toBe($tracking)
            ->and($replay->json('data.request.request_code'))->toBe($requestCode)
            ->and($replay->json('data.replayed'))->toBeTrue();

        $changed = $this->selfOrderPayload(['guest_name' => 'Ani']);
        $this->submitPublic($changed, key: $key)->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_payload_mismatch');

        $this->flushHeaders();
    });

    it('checks the server expected total and returns pricing context on mismatch', function () {
        $res = $this->submitPublic($this->selfOrderPayload(['expected_total' => '1.00']))->assertStatus(409);

        expect($res->json('code'))->toBe('price_changed')
            ->and($res->json('pricing.estimated_total'))->toBe('25000.00')
            ->and($res->json('items.0.line_total'))->toBe('25000.00')
            ->and(SelfOrderRequest::query()->count())->toBe(0);

        $this->flushHeaders();
    });

    it('lets the guest read and cancel only their own request with the tracking token', function () {
        $res = $this->submitPublic()->assertCreated();
        $tracking = $res->json('data.tracking_token');
        $url = '/api/v1/public/self-order/'.$this->qrToken.'/requests/'.$tracking;

        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'pending_confirmation');
        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.str_repeat('a', 64))
            ->assertNotFound();

        $otherTable = DiningTable::factory()->create([
            'outlet_id' => $this->outlet->id,
            'dining_area_id' => $this->table->dining_area_id,
        ]);
        $otherToken = $this->issueQr(tableId: (int) $otherTable->id);
        $this->getJson('/api/v1/public/self-order/'.$otherToken.'/requests/'.$tracking)->assertNotFound();

        $this->postJson($url.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($url.'/cancel')->assertStatus(409);
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect(SelfOrderEvent::query()->where('event_type', 'request_cancelled_by_guest')->count())->toBe(1);
        $this->flushHeaders();
    });

    it('expires pending requests and enforces the max pending per table limit', function () {
        $first = $this->submitPublic()->assertCreated();
        SelfOrderRequest::query()->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.$first->json('data.tracking_token'))
            ->assertOk()
            ->assertJsonPath('data.status', 'expired');

        $this->submitPublic()->assertCreated();
        $this->submitPublic()->assertCreated();
        $this->submitPublic()->assertCreated();
        $this->flushHeaders();

        $this->submitPublic()->assertStatus(409)->assertJsonPath('code', 'table_pending_limit_reached');
        $this->flushHeaders();
    });

    it('rejects submissions when shift is closed, outlet inactive, or table inactive', function () {
        $this->cashierShift->update(['status' => 'closed']);
        $this->submitPublic()->assertStatus(409)->assertJsonPath('code', 'outlet_not_accepting_orders');

        $this->cashierShift->update(['status' => 'open']);
        $this->table->update(['is_active' => false]);
        $this->submitPublic()->assertNotFound()->assertJsonPath('code', 'table_qr_not_found');

        $this->table->update(['is_active' => true]);
        $this->outlet->update(['is_active' => false]);
        $this->submitPublic()->assertForbidden()->assertJsonPath('code', 'self_order_disabled');
        $this->flushHeaders();
    });
});
