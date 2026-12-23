<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Immutable cash-in/cash-out entry of the cash drawer.
 *
 * Corrections are opposite entries linked through `reverses_movement_id`;
 * the ledger never updates or deletes a row.
 *
 * @property int $cashier_shift_id
 * @property string $type
 * @property string $amount
 * @property int|null $reverses_movement_id
 * @property string $idempotency_key
 * @property string $request_fingerprint
 */
class CashierShiftCashMovement extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const TYPE_CASH_IN = 'CASH_IN';

    public const TYPE_CASH_OUT = 'CASH_OUT';

    public const TYPES = [self::TYPE_CASH_IN, self::TYPE_CASH_OUT];

    protected $fillable = [
        'outlet_id',
        'cashier_shift_id',
        'type',
        'category',
        'amount',
        'reason',
        'reference_note',
        'reverses_movement_id',
        'created_by_user_id',
        'approved_by_user_id',
        'idempotency_key',
        'request_fingerprint',
        'occurred_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'cashier_shift_id' => 'integer',
        'amount' => 'decimal:2',
        'reverses_movement_id' => 'integer',
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /**
     * @return BelongsTo<CashierShiftCashMovement, $this>
     */
    public function reversesMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }

    /**
     * @return HasOne<CashierShiftCashMovement, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_movement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
