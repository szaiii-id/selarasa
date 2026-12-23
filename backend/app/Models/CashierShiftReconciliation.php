<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Frozen Z-Report snapshot of one cashier shift (PRD-SR-SHF-002).
 * Immutable at the database level; post-close voids are computed dynamically
 * from orders instead of rewriting this row.
 *
 * @property int $cashier_shift_id
 * @property int $outlet_id
 * @property string $reconciliation_type
 * @property string $expected_balance
 * @property string $closing_balance
 * @property string $variance
 * @property bool $requires_variance_note
 * @property bool $blind_close_applied
 */
class CashierShiftReconciliation extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const TYPE_NORMAL_CLOSE = 'normal_close';

    public const TYPE_FORCE_CLOSE_COUNTED = 'force_close_counted';

    public const TYPE_FORCE_CLOSE_RECONCILED = 'force_close_reconciled';

    public const TYPES = [
        self::TYPE_NORMAL_CLOSE,
        self::TYPE_FORCE_CLOSE_COUNTED,
        self::TYPE_FORCE_CLOSE_RECONCILED,
    ];

    protected $fillable = [
        'cashier_shift_id',
        'outlet_id',
        'reconciliation_type',
        'opening_balance',
        'cash_sales_gross',
        'in_shift_void_cash_total',
        'aggregator_sales_total',
        'in_shift_void_aggregator_total',
        'cash_in_total',
        'cash_out_total',
        'expected_balance',
        'closing_balance',
        'variance',
        'order_count_completed',
        'order_count_voided_in_shift',
        'cash_movement_count',
        'reversal_count',
        'channel_breakdown_snapshot',
        'handover_segments_snapshot',
        'denomination_breakdown',
        'cash_rounding_total',
        'non_cash_direct_sales_total',
        'in_shift_void_non_cash_direct_total',
        'payment_method_breakdown_snapshot',
        'blind_close_applied',
        'requires_variance_note',
        'closed_by_user_id',
        'reconciled_by_user_id',
        'idempotency_key',
        'request_fingerprint',
        'shift_ended_at',
        'reconciled_at',
    ];

    protected $casts = [
        'cashier_shift_id' => 'integer',
        'outlet_id' => 'integer',
        'opening_balance' => 'decimal:2',
        'cash_sales_gross' => 'decimal:2',
        'in_shift_void_cash_total' => 'decimal:2',
        'aggregator_sales_total' => 'decimal:2',
        'in_shift_void_aggregator_total' => 'decimal:2',
        'cash_in_total' => 'decimal:2',
        'cash_out_total' => 'decimal:2',
        'expected_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'variance' => 'decimal:2',
        'order_count_completed' => 'integer',
        'order_count_voided_in_shift' => 'integer',
        'cash_movement_count' => 'integer',
        'reversal_count' => 'integer',
        'channel_breakdown_snapshot' => 'array',
        'handover_segments_snapshot' => 'array',
        'denomination_breakdown' => 'array',
        'cash_rounding_total' => 'decimal:2',
        'non_cash_direct_sales_total' => 'decimal:2',
        'in_shift_void_non_cash_direct_total' => 'decimal:2',
        'payment_method_breakdown_snapshot' => 'array',
        'blind_close_applied' => 'boolean',
        'requires_variance_note' => 'boolean',
        'shift_ended_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by_user_id');
    }

    /**
     * @return HasOne<CashierShiftReconciliationNote, $this>
     */
    public function note(): HasOne
    {
        return $this->hasOne(CashierShiftReconciliationNote::class);
    }
}
