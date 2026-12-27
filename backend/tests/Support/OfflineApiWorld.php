<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Outlet;
use App\Models\PosDevice;
use App\Models\User;
use App\Support\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Offline sync payload builders shared by the feature and concurrency tests.
 * Requires OrderApiWorld.
 */
trait OfflineApiWorld
{
    protected function registerOfflineDevice(?User $actor = null, ?string $uuid = null, ?string $label = null): array
    {
        Sanctum::actingAs($actor ?? $this->cashier);

        $response = $this->postJson('/api/v1/pos/offline/devices/register', array_filter([
            'device_uuid' => $uuid ?? (string) Str::uuid(),
            'label' => $label,
        ], static fn (mixed $value): bool => $value !== null));

        $response->assertCreated();

        return $response->json('data');
    }

    protected function registerDeviceRecord(Outlet $outlet, User $actor): PosDevice
    {
        $data = $this->registerOfflineDevice($actor);

        return PosDevice::query()->findOrFail((int) $data['id']);
    }

    /**
     * @return array<string, string>
     */
    protected function offlineTaxConfig(): array
    {
        return [
            'tax_rate_percent' => BcMath::round((string) $this->channelConfig->tax_rate_percent, 2),
            'service_charge_rate_percent' => BcMath::round((string) $this->channelConfig->service_charge_rate_percent, 2),
            'tax_inclusive' => (bool) $this->channelConfig->tax_inclusive,
            'service_charge_taxable' => (bool) $this->channelConfig->service_charge_taxable,
        ];
    }

    /**
     * Mirror ChannelTaxService for the single-line default order used in tests.
     *
     * @return array{subtotal_amount: string, service_charge_amount: string, item_tax_amount: string, service_charge_tax_amount: string, tax_amount: string, rounding_amount: string, grand_total: string}
     */
    protected function offlineTotals(
        string $unitPrice = '25000.00',
        int $quantity = 1,
        bool $taxable = true,
        bool $serviceable = true,
        ?array $taxConfig = null,
    ): array {
        $taxConfig ??= $this->offlineTaxConfig();
        $subtotal = BcMath::round(bcmul($unitPrice, (string) $quantity, BcMath::SCALE), 2);
        $serviceRate = (string) $taxConfig['service_charge_rate_percent'];
        $taxRate = (string) $taxConfig['tax_rate_percent'];
        $serviceCharge = $serviceable
            ? BcMath::round(bcdiv(bcmul($subtotal, $serviceRate, BcMath::SCALE), '100', BcMath::SCALE), 2)
            : '0.00';
        $itemTax = '0.00';

        if ($taxable) {
            if ((bool) $taxConfig['tax_inclusive']) {
                $itemTax = BcMath::round(bcdiv(
                    bcmul($subtotal, $taxRate, BcMath::SCALE),
                    bcadd('100', $taxRate, BcMath::SCALE),
                    BcMath::SCALE,
                ), 2);
            } else {
                $itemTax = BcMath::round(bcdiv(bcmul($subtotal, $taxRate, BcMath::SCALE), '100', BcMath::SCALE), 2);
            }
        }

        $serviceChargeTax = $taxable && (bool) $taxConfig['service_charge_taxable']
            ? BcMath::round(bcdiv(bcmul($serviceCharge, $taxRate, BcMath::SCALE), '100', BcMath::SCALE), 2)
            : '0.00';
        $tax = bcadd($itemTax, $serviceChargeTax, 2);
        $grand = (bool) $taxConfig['tax_inclusive']
            ? bcadd(bcadd($subtotal, $serviceCharge, 2), $serviceChargeTax, 2)
            : bcadd(bcadd($subtotal, $serviceCharge, 2), $tax, 2);

        return [
            'subtotal_amount' => $subtotal,
            'service_charge_amount' => $serviceCharge,
            'item_tax_amount' => $itemTax,
            'service_charge_tax_amount' => $serviceChargeTax,
            'tax_amount' => $tax,
            'rounding_amount' => '0.00',
            'grand_total' => $grand,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function offlineOrderPayload(PosDevice $device, array $overrides = [], ?User $actor = null): array
    {
        $shift = $this->cashierShift;
        $unitPrice = (string) ($overrides['unit_price'] ?? '25000.00');
        $quantity = (int) ($overrides['quantity'] ?? 1);
        $taxable = (bool) ($overrides['is_taxable'] ?? $this->product->is_taxable);
        $serviceable = (bool) ($overrides['is_service_chargeable'] ?? $this->product->is_service_chargeable);
        $taxConfig = $overrides['tax_config'] ?? $this->offlineTaxConfig();
        $totals = $this->offlineTotals($unitPrice, $quantity, $taxable, $serviceable, $taxConfig);
        $paymentMethod = (string) ($overrides['payment_method'] ?? 'cash');
        $roundingMode = (string) ($overrides['rounding_mode'] ?? 'none');

        if (isset($overrides['totals']) && is_array($overrides['totals'])) {
            $totals = array_merge($totals, $overrides['totals']);
        }

        $occurredAt = isset($overrides['occurred_at'])
            ? Carbon::parse((string) $overrides['occurred_at'])
            : now();
        $deviceOccurredAt = isset($overrides['device_occurred_at'])
            ? Carbon::parse((string) $overrides['device_occurred_at'])
            : $occurredAt->copy();

        $payment = [
            'payment_method' => $paymentMethod,
            'amount' => $overrides['payment_amount'] ?? $totals['grand_total'],
            'cash_received' => $paymentMethod === 'cash'
                ? ($overrides['cash_received'] ?? $totals['grand_total'])
                : null,
            'reference_number' => $paymentMethod === 'cash' ? null : ($overrides['reference_number'] ?? 'EDC-REF-001'),
            'issuer_label' => $paymentMethod === 'cash' ? null : ($overrides['issuer_label'] ?? 'BCA'),
            'card_last4' => $paymentMethod === 'cash' ? null : ($overrides['card_last4'] ?? '1234'),
        ];

        $item = [
            'variant_id' => $this->variant->id,
            'quantity' => $quantity,
            'product_name' => $this->product->name,
            'variant_name' => $this->variant->name,
            'sku' => $this->variant->sku,
            'unit_base_price' => BcMath::round($unitPrice, 2),
            'unit_modifiers_total' => '0.00',
            'unit_price' => BcMath::round($unitPrice, 2),
            'line_subtotal' => BcMath::round(bcmul($unitPrice, (string) $quantity, BcMath::SCALE), 2),
            'is_taxable' => $taxable,
            'is_service_chargeable' => $serviceable,
            'selected_option_ids' => [],
            'modifiers' => [],
            'notes' => null,
        ];

        if (isset($overrides['item']) && is_array($overrides['item'])) {
            $item = array_merge($item, $overrides['item']);
        }

        $payload = array_merge([
            'client_order_uuid' => (string) Str::uuid(),
            'offline_ref_number' => 'OFF-'.$device->device_code.'-'.now()->format('Ymd').'-0001',
            'cashier_shift_id' => $shift->id,
            'cashier_user_id' => $overrides['cashier_user_id'] ?? $actor?->id ?? $this->cashier->id,
            'channel_id' => $this->channel->id,
            'tax_config' => $taxConfig,
            'rounding_mode' => $roundingMode,
            'device_occurred_at' => $deviceOccurredAt->toIso8601String(),
            'occurred_at' => $occurredAt->toIso8601String(),
            'catalog_version' => 'test-catalog-v1',
            'customer_note' => null,
            'items' => [$item],
            'payments' => [$payment],
        ], $totals);

        if (isset($overrides['items'])) {
            $payload['items'] = $overrides['items'];
        }

        if (isset($overrides['payments'])) {
            $payload['payments'] = $overrides['payments'];
        }

        foreach (array_keys($overrides) as $key) {
            if (in_array($key, ['payments', 'items', 'unit_price', 'quantity', 'is_taxable', 'is_service_chargeable', 'tax_config', 'payment_method', 'rounding_mode', 'occurred_at', 'device_occurred_at', 'totals', 'item', 'payment_amount', 'cash_received', 'reference_number', 'issuer_label', 'card_last4'], true)) {
                continue;
            }

            $payload[$key] = $overrides[$key];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function syncOffline(PosDevice $device, array $orderOverrides = [], ?User $actor = null, bool $adminOverride = false, ?string $overrideReason = null): TestResponse
    {
        Sanctum::actingAs($actor ?? $this->cashier);

        $order = $this->offlineOrderPayload($device, $orderOverrides);

        return $this->postJson('/api/v1/pos/sync/orders', array_filter([
            'device_uuid' => $device->device_uuid,
            'admin_override' => $adminOverride ?: null,
            'override_reason' => $overrideReason,
            'orders' => [$order],
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     */
    protected function syncOfflineBatch(PosDevice $device, array $orders, ?User $actor = null, bool $adminOverride = false, ?string $overrideReason = null): TestResponse
    {
        Sanctum::actingAs($actor ?? $this->cashier);

        return $this->postJson('/api/v1/pos/sync/orders', array_filter([
            'device_uuid' => $device->device_uuid,
            'admin_override' => $adminOverride ?: null,
            'override_reason' => $overrideReason,
            'orders' => $orders,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
