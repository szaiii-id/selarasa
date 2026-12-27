<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use RuntimeException;

class StockMovement extends Model
{
    use HasFactory;

    /**
     * Disable auto-management of updated_at.
     * This model is an immutable audit trail — only created_at is relevant.
     */
    const UPDATED_AT = null;

    /**
     * Types accepted since the pre-costing contract. Still written when the
     * legacy payload (movement_type IN/OUT/ADJUSTMENT) is used, so the locked
     * JSON contract does not change.
     */
    public const LEGACY_TYPES = ['IN', 'OUT', 'ADJUSTMENT'];

    /**
     * Costed vocabulary of the Moving WAC ledger.
     */
    public const COSTED_TYPES = [
        'PURCHASE_IN',
        'BONUS_IN',
        'MANUAL_OUT',
        'WASTE_OUT',
        'MANUAL_ADJUST',
        'REVERSAL',
        'SALE_OUT',
        'SALE_REVERSAL',
        'REFUND_RESTOCK',
    ];

    public const TRANSFER_TYPES = [
        'TRANSFER_OUT',
        'TRANSFER_IN',
        'TRANSFER_RETURN',
    ];

    /**
     * Whitelist movement types — single source of truth.
     */
    public const TYPES = [...self::LEGACY_TYPES, ...self::COSTED_TYPES, ...self::TRANSFER_TYPES];

    /**
     * Types a client may record through the movement endpoint. REVERSAL is
     * excluded: it is only written by the reversal endpoint.
     */
    public const RECORDABLE_TYPES = [
        ...self::LEGACY_TYPES,
        'PURCHASE_IN',
        'BONUS_IN',
        'MANUAL_OUT',
        'WASTE_OUT',
        'MANUAL_ADJUST',
    ];

    /**
     * Types that increase the balance.
     */
    public const INBOUND_TYPES = ['IN', 'PURCHASE_IN', 'BONUS_IN', 'SALE_REVERSAL', 'REFUND_RESTOCK'];

    /**
     * Types that decrease the balance.
     */
    public const OUTBOUND_TYPES = ['OUT', 'MANUAL_OUT', 'WASTE_OUT', 'SALE_OUT'];

    /**
     * Types whose quantity is a signed delta.
     */
    public const ADJUSTMENT_TYPES = ['ADJUSTMENT', 'MANUAL_ADJUST'];

    protected $fillable = [
        'raw_material_id',
        'user_id',
        'movement_type',
        'quantity',
        'balance_before',
        'balance_after',
        'reason',
        'reference_id',
        'outlet_id',
        'qty_delta',
        'input_unit_id',
        'input_qty',
        'cost_input_mode',
        'gross_total_cost',
        'discount_amount',
        'allocated_extra_cost',
        'net_total_cost',
        'unit_cost_snapshot',
        'wac_before',
        'wac_after',
        'value_before',
        'value_delta',
        'value_after',
        'cost_source',
        'reference_movement_id',
        'order_item_id',
        'approved_by',
        'idempotency_key',
        'request_fingerprint',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'balance_before' => 'decimal:4',
        'balance_after' => 'decimal:4',
        'qty_delta' => 'decimal:4',
        'input_qty' => 'decimal:4',
        'gross_total_cost' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'allocated_extra_cost' => 'decimal:2',
        'net_total_cost' => 'decimal:2',
        'unit_cost_snapshot' => 'decimal:4',
        'wac_before' => 'decimal:4',
        'wac_after' => 'decimal:4',
        'value_before' => 'decimal:4',
        'value_delta' => 'decimal:4',
        'value_after' => 'decimal:4',
    ];

    // ==========================================
    // IMMUTABILITY GUARDS
    // ==========================================

    /**
     * Block mass update at the model level.
     *
     * PRD: "Immutable: Data mutasi tidak memiliki fitur Update atau Delete.
     *       Jika staf salah input +10 kg, dia harus membuat input baru
     *       berupa Adjustment -10 kg beserta alasannya."
     *
     * For legitimate corrections, use a NEW movement (ADJUSTMENT).
     * For testing/seeding, use DB::table('stock_movements')->insert().
     *
     * @throws RuntimeException
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException(
            'Stock movements are immutable and cannot be updated. '.
            'Create a new ADJUSTMENT movement to correct the stock level instead.'
        );
    }

    /**
     * Block delete at the model level.
     *
     * PRD: Audit trail must be preserved forever.
     *
     * @throws RuntimeException
     */
    public function delete(): ?bool
    {
        throw new RuntimeException(
            'Stock movements are immutable and cannot be deleted. '.
            'The audit trail must be preserved for accountability.'
        );
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * Get the raw material associated with the stock movement.
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    /**
     * Get the user who performed the stock movement.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function inputUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'input_unit_id');
    }

    /**
     * Original movement this row reverses (or corrects).
     *
     * @return BelongsTo<StockMovement, $this>
     */
    public function referenceMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reference_movement_id');
    }

    /**
     * The REVERSAL row that corrects this movement, if any.
     *
     * @return HasOne<StockMovement, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reference_movement_id')
            ->where('movement_type', 'REVERSAL');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Scope a query to filter movements by specific type (IN, OUT, ADJUSTMENT).
     *
     * Type is normalized (uppercase + trim). Invalid types return an empty
     * result set instead of silently matching wrong rows.
     */
    public function scopeOfType(Builder $query, string $type): Builder
    {
        $type = strtoupper(trim($type));

        if (! in_array($type, self::TYPES, true)) {
            // Return empty result for invalid type — fail-safe
            return $query->whereRaw('1 = 0');
        }

        return $query->where('movement_type', $type);
    }

    /**
     * Scope a query to order the movements starting from the newest.
     *
     * Tie-breaker applied: primary sort by time, secondary sort by ID.
     * This guarantees stable ordering even when multiple movements share
     * the same created_at timestamp (common in bulk POS transactions).
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }
}
