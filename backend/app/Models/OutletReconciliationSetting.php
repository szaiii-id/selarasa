<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-outlet cash reconciliation thresholds (PRD-SR-SHF-002).
 *
 * @property int $outlet_id
 * @property string $cash_out_approval_threshold
 * @property string $variance_note_threshold
 * @property bool $blind_close_enabled
 * @property bool $enforce_cash_out_balance_guard
 * @property int $version
 */
class OutletReconciliationSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'cash_out_approval_threshold',
        'variance_note_threshold',
        'blind_close_enabled',
        'enforce_cash_out_balance_guard',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'cash_out_approval_threshold' => 'decimal:2',
        'variance_note_threshold' => 'decimal:2',
        'blind_close_enabled' => 'boolean',
        'enforce_cash_out_balance_guard' => 'boolean',
        'version' => 'integer',
    ];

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
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
