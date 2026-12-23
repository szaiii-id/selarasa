<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashierShiftHandover extends Model
{
    use HasFactory;

    protected $fillable = [
        'cashier_shift_id',
        'from_user_id',
        'to_user_id',
        'amount_counted',
        'expected_at_handover',
        'variance_at_handover',
        'notes',
        'denomination_breakdown',
        'blind_close_applied',
        'counted_at',
    ];

    protected $casts = [
        'amount_counted' => 'decimal:2',
        'expected_at_handover' => 'decimal:2',
        'variance_at_handover' => 'decimal:2',
        'denomination_breakdown' => 'array',
        'blind_close_applied' => 'boolean',
        'counted_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
