<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OutletSelfOrderSetting;
use App\Models\TableQrToken;
use App\Models\User;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait SelfOrderApiWorld
{
    use OrderApiWorld;

    protected DiningTable $table;

    protected OutletSelfOrderSetting $selfOrderSetting;

    protected string $qrToken;

    protected function setUpSelfOrderWorld(): void
    {
        config()->set('self_order.enabled', true);
        config()->set('self_order.public_base_url', 'https://pos.example.test');
        config()->set('self_order.tracking_hmac_key', 'test-self-order-tracking-secret');

        $area = DiningArea::factory()->create(['outlet_id' => $this->outlet->id]);
        $this->table = DiningTable::factory()->create([
            'outlet_id' => $this->outlet->id,
            'dining_area_id' => $area->id,
            'code' => 'A01',
            'name' => 'Meja A01',
        ]);

        $this->selfOrderSetting = OutletSelfOrderSetting::query()->updateOrCreate(
            ['outlet_id' => $this->outlet->id],
            [
                'self_order_enabled' => true,
                'self_order_require_confirmation' => true,
                'self_order_sales_channel_id' => $this->channel->id,
                'max_pending_per_table' => 3,
                'max_items_per_request' => 30,
                'request_ttl_minutes' => 30,
            ],
        );

        $this->qrToken = $this->issueQr();
    }

    protected function issueQr(?User $actor = null, ?int $tableId = null): string
    {
        $result = app(TableQrService::class)->generate(
            (int) $this->outlet->id,
            $tableId ?? (int) $this->table->id,
            $actor ?? $this->admin,
        );

        return $result['token'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function selfOrderPayload(array $overrides = []): array
    {
        return array_merge([
            'guest_name' => 'Budi',
            'order_note' => 'Tidak pedas',
            'expected_total' => '25000.00',
            'items' => [
                [
                    'product_ref' => $this->product->public_id,
                    'variant_ref' => $this->variant->public_id,
                    'qty' => 1,
                    'modifiers' => [],
                    'item_note' => 'Tanpa es',
                ],
            ],
        ], $overrides);
    }

    public function submitPublic(array $payload = [], ?string $token = null, ?string $key = null): TestResponse
    {
        return $this->withHeaders([
            'Idempotency-Key' => $key ?? (string) Str::uuid(),
            'Accept' => 'application/json',
        ])->postJson('/api/v1/public/self-order/'.($token ?? $this->qrToken).'/requests', $payload ?: $this->selfOrderPayload());
    }

    protected function publicTokenExists(string $plain): bool
    {
        return TableQrToken::query()->where('token_hash', hash('sha256', $plain))->exists();
    }
}
