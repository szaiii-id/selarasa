<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Write-once variance note attached to a reconciliation.
 *
 * @property int $cashier_shift_reconciliation_id
 * @property string $note
 */
class CashierShiftReconciliationNote extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'cashier_shift_reconciliation_id',
        'note',
        'submitted_by_user_id',
        'submitted_at',
    ];

    protected $casts = [
        'cashier_shift_reconciliation_id' => 'integer',
        'submitted_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<CashierShiftReconciliation, $this>
     */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(CashierShiftReconciliation::class, 'cashier_shift_reconciliation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
