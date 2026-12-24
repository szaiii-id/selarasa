<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTOs\StockMovementData;
use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\CashierShiftHandover;
use App\Models\CashierShiftReconciliation;
use App\Models\CashierShiftReconciliationNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Order\OrderPricingService;
use App\Services\Shift\ShiftReconciliationService;
use App\Support\BcMath;
use App\Support\OrderStockReference;
use App\Support\OutletContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * Deterministic demo order history for local/testing (PRD-SR-REP-001, W9).
 *
 * Creates 14 days of closed shifts with orders, payments, cash drawer
 * movements, one handover, one in-shift void, one post-close void, one
 * missing_recipe order and reconciliation snapshots (one short shift).
 * Idempotent: a day is skipped when its first deterministic order exists.
 * It never leaves an open shift behind.
 */
class DemoOrderSeeder extends Seeder
{
    private const DAYS = 14;

    private const ORDER_PREFIX = 'DEMO-ORD';

    private Outlet $outlet;

    private User $admin;

    private User $cashier;

    private User $secondCashier;

    private Shift $masterShift;

    private RawMaterial $demoMaterial;

    private OrderPricingService $pricing;

    private ShiftReconciliationService $reconciliation;

    private InventoryService $inventory;

    /** @var Collection<int, SalesChannel> */
    private $channels;

    /** @var Collection<int, OutletSalesChannel> */
    private $configs;

    /** @var Collection<string, ProductVariant> */
    private $variants;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('DemoOrderSeeder is only for local/testing; skipping.');

            return;
        }

        $this->boot();

        for ($offset = 0; $offset < self::DAYS; $offset++) {
            $this->seedDay($offset);
        }

        $this->seedPostCloseVoid();

        $this->command?->info('Demo order history seeded.');
    }

    private function boot(): void
    {
        $this->outlet = Outlet::query()->where('code', config('outlet.default_code'))->firstOrFail();
        app(OutletContext::class)->useOutlet($this->outlet);

        $this->admin = User::query()->where('role', Role::Admin)->firstOrFail();
        $this->cashier = User::query()->where('username', 'cashier')->firstOrFail();
        $this->secondCashier = User::query()->firstOrCreate(
            ['username' => 'cashier_demo'],
            [
                'name' => 'Cashier Demo',
                'password' => Hash::make('selarasa01'),
                'pin_code' => Hash::make('123456'),
                'role' => Role::Cashier,
                'is_active' => true,
            ],
        );

        $this->masterShift = Shift::query()->orderBy('id')->first()
            ?? Shift::query()->create([
                'name' => 'Demo Shift',
                'outlet_id' => $this->outlet->id,
                'start_time' => '08:00:00',
                'end_time' => '20:00:00',
                'is_active' => true,
                'version' => 0,
            ]);
        $this->demoMaterial = RawMaterial::query()->where('sku', 'RM-DEMO-RICE')->firstOrFail();

        $this->pricing = app(OrderPricingService::class);
        $this->reconciliation = app(ShiftReconciliationService::class);
        $this->inventory = app(InventoryService::class);

        $this->channels = SalesChannel::query()->whereIn('code', ['dine_in', 'gofood'])->get()->keyBy('code');
        $this->configs = OutletSalesChannel::query()->where('outlet_id', $this->outlet->id)->get()->keyBy('sales_channel_id');
        $this->variants = ProductVariant::query()
            ->with('product')
            ->whereIn('sku', ['VAR-DEMO-NASGOR-REG', 'VAR-DEMO-KOPISUSU-REG', 'VAR-DEMO-TEH-REG'])
            ->get()
            ->keyBy('sku');
    }

    private function seedDay(int $offset): void
    {
        $day = CarbonImmutable::now($this->outlet->timezone)->subDays($offset)->startOfDay();
        $firstOrderNumber = self::ORDER_PREFIX.'-'.$day->format('Ymd').'-1';

        if (Order::query()->where('order_number', $firstOrderNumber)->exists()) {
            return;
        }

        $start = $day->setTime(8, 0);
        $end = $day->setTime(20, 0);

        $shift = CashierShift::query()->create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $this->cashier->id,
            'shift_id' => $this->masterShift->id,
            'opening_balance' => '300000.00',
            // Created closed: CashierShiftSeeder may already hold the single
            // open shift per user, and the demo must never leave one open.
            'status' => CashierShift::STATUS_CLOSED,
            'ended_at' => $end,
            'started_at' => $start,
            'notes' => 'Demo order seed',
            'version' => 0,
            'reconciliation_status' => CashierShift::RECONCILIATION_OPEN,
        ]);

        $dineIn = $this->channels['dine_in'];
        $gofood = $this->channels['gofood'];

        $this->createOrder($shift, $firstOrderNumber, $dineIn, $this->variants['VAR-DEMO-NASGOR-REG'], 2, $start->addHour());
        $this->createOrder($shift, self::ORDER_PREFIX.'-'.$day->format('Ymd').'-2', $dineIn, $this->variants['VAR-DEMO-KOPISUSU-REG'], 1, $start->addHours(3));
        $this->createOrder($shift, self::ORDER_PREFIX.'-'.$day->format('Ymd').'-3', $gofood, $this->variants['VAR-DEMO-TEH-REG'], 2, $start->addHours(5));

        if ($offset % 4 === 0) {
            $this->createOrder($shift, self::ORDER_PREFIX.'-'.$day->format('Ymd').'-4', $dineIn, $this->variants['VAR-DEMO-TEH-REG'], 1, $start->addHours(8));
        }

        if ($offset === 0) {
            // Split tender for the E2E: QRIS + cash on one order.
            $this->createOrder(
                $shift,
                self::ORDER_PREFIX.'-'.$day->format('Ymd').'-7',
                $dineIn,
                $this->variants['VAR-DEMO-NASGOR-REG'],
                1,
                $start->addHours(9),
                splitNonCash: '10000.00',
            );
        }

        if ($offset === 5) {
            $this->createOrder(
                $shift,
                self::ORDER_PREFIX.'-'.$day->format('Ymd').'-5',
                $dineIn,
                $this->variants['VAR-DEMO-NASGOR-REG'],
                1,
                $start->addHours(6),
                hppStatus: 'missing_recipe',
            );
        }

        if ($offset === 3) {
            $voided = $this->createOrder(
                $shift,
                self::ORDER_PREFIX.'-'.$day->format('Ymd').'-6',
                $dineIn,
                $this->variants['VAR-DEMO-NASGOR-REG'],
                1,
                $start->addHours(4),
            );
            $this->voidOrder($voided, $start->addHours(6), 'Demo in-shift void');
        }

        if ($offset === 6) {
            $this->handover($shift, $start->addHours(4));
        }

        if ($offset % 3 === 0) {
            $this->cashMovement($shift, 'CASH_IN', '100000.00', $start->addHours(2), 'Tambahan modal receh');
        }

        if ($offset % 5 === 0) {
            $this->cashMovement($shift, 'CASH_OUT', '45000.00', $start->addHours(7), 'Belanja es batu & galon');
        }

        $shift->refresh();
        $this->finaliseShift($shift, $offset, $end);
    }

    private function createOrder(
        CashierShift $shift,
        string $orderNumber,
        SalesChannel $channel,
        ProductVariant $variant,
        int $quantity,
        CarbonImmutable $completedAt,
        string $hppStatus = 'complete',
        ?string $splitNonCash = null,
    ): Order {
        $config = $this->configs[$channel->id];
        $unitPrice = (string) OutletVariantChannelPrice::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('product_variant_id', $variant->id)
            ->where('sales_channel_id', $channel->id)
            ->value('price');

        $unitHpp = $hppStatus === 'complete' ? '5000.00' : null;

        $pricing = $this->pricing->price([
            [
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'is_taxable' => (bool) $variant->product->is_taxable,
                'is_service_chargeable' => (bool) $variant->product->is_service_chargeable,
                'unit_hpp' => $unitHpp,
                'hpp_status' => $hppStatus,
            ],
        ], $config);

        $order = Order::query()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $shift->id,
            'cashier_user_id' => $shift->user_id,
            'sales_channel_id' => $channel->id,
            'order_number' => $orderNumber,
            'status' => Order::STATUS_COMPLETED,
            'idempotency_key' => $this->demoUuid('order-'.$orderNumber),
            'request_fingerprint' => hash('sha256', 'order-'.$orderNumber),
            'is_grace_period_order' => false,
            'has_stock_warning' => in_array($pricing->hppStatus, ['incomplete', 'missing_recipe'], true),
            'channel_code_snapshot' => $channel->code,
            'channel_name_snapshot' => $channel->name,
            'channel_type_snapshot' => $channel->channel_type,
            'commission_percent_snapshot' => $config->commission_percent,
            'tax_rate_percent_snapshot' => $config->tax_rate_percent,
            'service_charge_rate_percent_snapshot' => $config->service_charge_rate_percent,
            'tax_inclusive_snapshot' => (bool) $config->tax_inclusive,
            'service_charge_taxable_snapshot' => (bool) $config->service_charge_taxable,
            'subtotal_amount' => $pricing->subtotalAmount,
            'service_charge_amount' => $pricing->serviceChargeAmount,
            'item_tax_amount' => $pricing->itemTaxAmount,
            'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
            'tax_amount' => $pricing->taxAmount,
            'rounding_amount' => $pricing->roundingAmount,
            'grand_total' => $pricing->grandTotal,
            'commission_amount' => $pricing->commissionAmount,
            'net_proceeds' => $pricing->netProceeds,
            'merchant_payout_estimate' => $pricing->merchantPayoutEstimate,
            'total_hpp_snapshot' => $pricing->totalHpp,
            'hpp_status' => $pricing->hppStatus,
            'customer_note' => null,
            'version' => 0,
            'completed_at' => $completedAt,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'product_name_snapshot' => (string) $variant->product->name,
            'variant_name_snapshot' => (string) $variant->name,
            'sku_snapshot' => (string) $variant->sku,
            'is_taxable_snapshot' => (bool) $variant->product->is_taxable,
            'is_service_chargeable_snapshot' => (bool) $variant->product->is_service_chargeable,
            'unit_base_price' => $unitPrice,
            'unit_modifiers_total' => '0.00',
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'line_subtotal' => $pricing->lines[0]->lineSubtotal,
            'unit_hpp_snapshot' => $unitHpp,
            'line_hpp_snapshot' => $pricing->lines[0]->lineHpp,
            'hpp_status' => $hppStatus,
            'notes' => null,
        ]);

        $isCash = $channel->channel_type === SalesChannel::TYPE_DIRECT;

        if ($splitNonCash !== null) {
            $cashAmount = bcsub($pricing->grandTotal, $splitNonCash, 2);

            OrderPayment::query()->create([
                'order_id' => $order->id,
                'payment_method' => OrderPayment::METHOD_QRIS,
                'amount' => $splitNonCash,
                'cash_received' => null,
                'change_amount' => '0.00',
                'reference_number' => 'DEMO-QRIS-'.$orderNumber,
                'issuer_label' => 'QRIS Static',
                'recorded_by_user_id' => $shift->user_id,
                'paid_at' => $completedAt,
            ]);
            OrderPayment::query()->create([
                'order_id' => $order->id,
                'payment_method' => OrderPayment::METHOD_CASH,
                'amount' => $cashAmount,
                'cash_received' => bcadd($cashAmount, '20000.00', 2),
                'change_amount' => '20000.00',
                'recorded_by_user_id' => $shift->user_id,
                'paid_at' => $completedAt,
            ]);
        } else {
            OrderPayment::query()->create([
                'order_id' => $order->id,
                'payment_method' => $isCash ? OrderPayment::METHOD_CASH : OrderPayment::METHOD_EXTERNAL_AGGREGATOR,
                'amount' => $pricing->grandTotal,
                'cash_received' => $isCash ? bcadd($pricing->grandTotal, '50000.00', 2) : null,
                'change_amount' => $isCash ? '50000.00' : '0.00',
                'external_reference' => $isCash ? null : 'DEMO-'.$orderNumber,
                'recorded_by_user_id' => $shift->user_id,
                'paid_at' => $completedAt,
            ]);
        }

        // A real SALE_OUT so the BO order detail and void journey have a stock trail.
        if ($hppStatus !== 'missing_recipe') {
            $this->inventory->processStockMovement(
                new StockMovementData(
                    rawMaterialId: $this->demoMaterial->id,
                    movementType: 'SALE_OUT',
                    quantity: null,
                    reason: 'Demo sale '.$orderNumber,
                    referenceId: OrderStockReference::forOrder((int) $order->id),
                    inputQty: '1.0000',
                ),
                $this->admin,
                'demo-sale-'.$order->id.'-'.$this->demoMaterial->id,
                $this->outlet,
            );
        }

        return $order;
    }

    private function voidOrder(Order $order, CarbonImmutable $voidedAt, string $reason): void
    {
        $order->update([
            'status' => Order::STATUS_VOIDED,
            'voided_at' => $voidedAt,
            'voided_by' => $this->admin->id,
            'void_reason' => $reason,
            'version' => (int) $order->version + 1,
        ]);

        $this->reverseStock($order, $reason);
    }

    private function reverseStock(Order $order, string $reason): void
    {
        $sale = StockMovement::query()
            ->where('idempotency_key', 'demo-sale-'.$order->id.'-'.$this->demoMaterial->id)
            ->first();

        if ($sale === null) {
            return;
        }

        $this->inventory->reverseOrderSaleMovement(
            (int) $sale->id,
            $this->admin,
            $reason,
            'demo-reversal-'.$order->id.'-'.$this->demoMaterial->id,
        );
    }

    private function handover(CashierShift $shift, CarbonImmutable $at): void
    {
        $summary = $this->reconciliation->summarise($shift->fresh(), $at);

        CashierShiftHandover::query()->create([
            'cashier_shift_id' => $shift->id,
            'from_user_id' => $this->cashier->id,
            'to_user_id' => $this->secondCashier->id,
            'amount_counted' => $summary->expectedBalance,
            'expected_at_handover' => $summary->expectedBalance,
            'variance_at_handover' => '0.00',
            'denomination_breakdown' => null,
            'blind_close_applied' => true,
            'counted_at' => $at,
            'notes' => 'Demo handover',
        ]);

        $shift->update(['user_id' => $this->secondCashier->id, 'version' => (int) $shift->version + 1]);
    }

    private function cashMovement(
        CashierShift $shift,
        string $type,
        string $amount,
        CarbonImmutable $occurredAt,
        string $reason,
    ): void {
        CashierShiftCashMovement::query()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $shift->id,
            'type' => $type,
            'category' => $type === CashierShiftCashMovement::TYPE_CASH_IN ? 'float' : 'petty_purchase',
            'amount' => $amount,
            'reason' => $reason,
            'reference_note' => null,
            'reverses_movement_id' => null,
            'created_by_user_id' => $shift->user_id,
            'approved_by_user_id' => null,
            'idempotency_key' => $this->demoUuid('cash-'.$shift->id.'-'.$type.'-'.$occurredAt->format('YmdHis')),
            'request_fingerprint' => hash('sha256', 'cash-'.$shift->id.'-'.$type.'-'.$occurredAt->format('YmdHis')),
            'occurred_at' => $occurredAt,
        ]);
    }

    private function finaliseShift(CashierShift $shift, int $offset, CarbonImmutable $endedAt): void
    {
        $shift->refresh();
        $summary = $this->reconciliation->summarise($shift, $endedAt);

        $delta = match ($offset) {
            3 => '-5000.00',
            5 => '2000.00',
            default => '0.00',
        };

        $closing = BcMath::round(bcadd($summary->expectedBalance, $delta, 8), 2);
        $variance = BcMath::round(bcsub($closing, $summary->expectedBalance, 8), 2);
        $requiresNote = $this->reconciliation->requiresVarianceNote($variance, '0.00');

        $reconciliation = CashierShiftReconciliation::query()->create([
            ...$summary->toReconciliationAttributes(),
            'channel_breakdown_snapshot' => $summary->channelBreakdown,
            'cashier_shift_id' => $shift->id,
            'outlet_id' => $this->outlet->id,
            'reconciliation_type' => CashierShiftReconciliation::TYPE_NORMAL_CLOSE,
            'closing_balance' => $closing,
            'variance' => $variance,
            'handover_segments_snapshot' => $this->reconciliation->handoverSegments($shift, $endedAt, $closing),
            'denomination_breakdown' => null,
            'blind_close_applied' => true,
            'requires_variance_note' => $requiresNote,
            'closed_by_user_id' => $shift->user_id,
            'reconciled_by_user_id' => $shift->user_id,
            'idempotency_key' => $this->demoUuid('reconciliation-'.$shift->id),
            'request_fingerprint' => hash('sha256', 'reconciliation-'.$shift->id),
            'shift_ended_at' => $endedAt,
            'reconciled_at' => $endedAt,
        ]);

        $shift->update([
            'closing_balance' => $closing,
            'expected_balance' => $summary->expectedBalance,
            'variance' => $variance,
            'reconciliation_status' => CashierShift::RECONCILIATION_RECONCILED,
            'version' => (int) $shift->version + 1,
        ]);

        if ($requiresNote) {
            CashierShiftReconciliationNote::query()->create([
                'cashier_shift_reconciliation_id' => $reconciliation->id,
                'note' => 'Demo catatan selisih kas',
                'submitted_by_user_id' => $shift->user_id,
                'submitted_at' => $endedAt,
            ]);
        }
    }

    /**
     * Void one order after its shift ended: the frozen Z-Report must not move.
     */
    private function seedPostCloseVoid(): void
    {
        $day = CarbonImmutable::now($this->outlet->timezone)->subDays(2)->startOfDay();
        $order = Order::query()->where('order_number', self::ORDER_PREFIX.'-'.$day->format('Ymd').'-1')->first();

        if ($order === null || $order->voided_at !== null) {
            return;
        }

        $shiftEndedAt = $order->cashierShift?->ended_at ?? $day->setTime(20, 0);
        $this->voidOrder($order, CarbonImmutable::instance($shiftEndedAt)->addHours(13), 'Demo post-close void');
    }

    /**
     * Stable UUID from a seed so reruns hit the same rows.
     */
    private function demoUuid(string $seed): string
    {
        $hex = md5($seed);
        $hex[12] = '4';
        $hex[16] = ['8', '9', 'a', 'b'][hexdec($hex[16]) % 4];

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }
}
