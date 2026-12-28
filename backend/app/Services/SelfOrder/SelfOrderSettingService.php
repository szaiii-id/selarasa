<?php

declare(strict_types=1);

namespace App\Services\SelfOrder;

use App\Exceptions\ShiftVersionConflictException;
use App\Models\OutletSalesChannel;
use App\Models\OutletSelfOrderSetting;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-outlet Self Order configuration (admin writes, manager reads).
 */
final class SelfOrderSettingService
{
    public function show(int $outletId): OutletSelfOrderSetting
    {
        return OutletSelfOrderSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'self_order_enabled' => false,
                'self_order_require_confirmation' => true,
                'max_pending_per_table' => (int) config('self_order.max_pending_per_table', 3),
                'max_items_per_request' => (int) config('self_order.max_items_per_request', 30),
                'request_ttl_minutes' => (int) config('self_order.request_ttl_minutes', 30),
                'version' => 0,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $outletId, int $expectedVersion, array $data, User $actor): OutletSelfOrderSetting
    {
        $this->show($outletId);

        return DB::transaction(function () use ($outletId, $expectedVersion, $data, $actor): OutletSelfOrderSetting {
            $locked = OutletSelfOrderSetting::query()
                ->where('outlet_id', $outletId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->version !== $expectedVersion) {
                throw ShiftVersionConflictException::make($expectedVersion, (int) $locked->version);
            }

            if (array_key_exists('self_order_require_confirmation', $data)
                && ! filter_var($data['self_order_require_confirmation'], FILTER_VALIDATE_BOOLEAN)) {
                throw ValidationException::withMessages([
                    'self_order_require_confirmation' => ['Konfirmasi kasir wajib aktif pada versi MVP.'],
                ]);
            }

            $enabled = array_key_exists('self_order_enabled', $data)
                ? (bool) $data['self_order_enabled']
                : (bool) $locked->self_order_enabled;

            $channelId = array_key_exists('self_order_sales_channel_id', $data)
                ? ($data['self_order_sales_channel_id'] !== null ? (int) $data['self_order_sales_channel_id'] : null)
                : $locked->self_order_sales_channel_id;

            if ($channelId !== null) {
                $channel = SalesChannel::query()->whereKey($channelId)->where('is_active', true)->first();
                $outletConfig = OutletSalesChannel::query()
                    ->where('outlet_id', $outletId)
                    ->where('sales_channel_id', $channelId)
                    ->where('is_active', true)
                    ->first();
                if ($channel === null || $channel->channel_type === SalesChannel::TYPE_AGGREGATOR || $outletConfig === null) {
                    throw ValidationException::withMessages([
                        'self_order_sales_channel_id' => ['Channel harus channel aktif non-agregator yang aktif di outlet ini.'],
                    ]);
                }
            }

            if ($enabled && $channelId === null) {
                throw ValidationException::withMessages([
                    'self_order_sales_channel_id' => ['Channel penjualan wajib dipilih saat Self Order diaktifkan.'],
                ]);
            }

            $maxPending = array_key_exists('max_pending_per_table', $data)
                ? (int) $data['max_pending_per_table']
                : (int) $locked->max_pending_per_table;
            $maxItems = array_key_exists('max_items_per_request', $data)
                ? (int) $data['max_items_per_request']
                : (int) $locked->max_items_per_request;
            $ttl = array_key_exists('request_ttl_minutes', $data)
                ? (int) $data['request_ttl_minutes']
                : (int) $locked->request_ttl_minutes;

            if ($maxPending < 1 || $maxPending > 10) {
                throw ValidationException::withMessages(['max_pending_per_table' => ['Batas pesanan pending harus 1–10.']]);
            }
            if ($maxItems < 1 || $maxItems > 100) {
                throw ValidationException::withMessages(['max_items_per_request' => ['Batas item per pesanan harus 1–100.']]);
            }
            if ($ttl < 5 || $ttl > 180) {
                throw ValidationException::withMessages(['request_ttl_minutes' => ['Masa berlaku pesanan harus 5–180 menit.']]);
            }

            $locked->update([
                'self_order_enabled' => $enabled,
                'self_order_require_confirmation' => true,
                'self_order_sales_channel_id' => $channelId,
                'max_pending_per_table' => $maxPending,
                'max_items_per_request' => $maxItems,
                'request_ttl_minutes' => $ttl,
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }
}
