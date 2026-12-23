<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CashierShift extends Model
{
    use HasFactory;

    // ==========================================
    // CONSTANTS
    // ==========================================
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const RECONCILIATION_OPEN = 'open';

    public const RECONCILIATION_PENDING_COUNT = 'pending_count';

    public const RECONCILIATION_RECONCILED = 'reconciled';

    public const RECONCILIATION_LEGACY = 'legacy_unreconciled';

    protected $fillable = [
        'outlet_id',
        'user_id',
        'closed_by_user_id',
        'shift_id',
        'opening_balance',
        'closing_balance',
        'expected_balance',
        'variance',
        'status',
        'version',
        'reconciliation_status',
        'started_at',
        'ended_at',
        'notes',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'expected_balance' => 'decimal:2',
        'variance' => 'decimal:2',
        'version' => 'integer',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * Get the outlet the shift session runs in.
     *
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * Get the user (cashier) that owns the shift session.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the master shift associated with this session.
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * Get the handovers associated with this shift session.
     *
     * @return HasMany<CashierShiftHandover, $this>
     */
    public function handovers(): HasMany
    {
        return $this->hasMany(CashierShiftHandover::class);
    }

    /**
     * Open bills currently carried by this shift's outlet.
     *
     * @return HasMany<OpenBill, $this>
     */
    public function openBills(): HasMany
    {
        // Open bills live at outlet level (carry-over), not per shift.
        return $this->hasMany(OpenBill::class, 'outlet_id', 'outlet_id');
    }

    /**
     * Cash drawer movements of this shift.
     *
     * @return HasMany<CashierShiftCashMovement, $this>
     */
    public function cashMovements(): HasMany
    {
        return $this->hasMany(CashierShiftCashMovement::class);
    }

    /**
     * Frozen Z-Report of this shift, once reconciled.
     *
     * @return HasOne<CashierShiftReconciliation, $this>
     */
    public function reconciliation(): HasOne
    {
        return $this->hasOne(CashierShiftReconciliation::class);
    }

    /**
     * Get the user who closed the shift session.
     */
    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Scope a query to only include currently open shifts.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * Scope a query to only include shifts for a specific user.
     */
    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    // ==========================================
    // HELPER METHODS
    // ==========================================

    /**
     * Check if the shift session is still open.
     */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /**
     * Check if there is a cash variance (shortage or overage).
     */
    public function hasVariance(): bool
    {
        return $this->variance !== null && $this->variance != 0;
    }
}
