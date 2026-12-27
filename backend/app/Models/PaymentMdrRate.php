<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versioned append-only MDR rate (PRD-SR-PAY-003 §4.1 / DL-PAY3-09).
 *
 * Amount tiers are inclusive, while effective periods are half-open
 * [effective_from, effective_to).
 *
 * @property int $id
 * @property int|null $outlet_id
 * @property string $provider
 * @property string $payment_method
 * @property string $min_amount
 * @property string|null $max_amount
 * @property string $percent_rate
 * @property string $fixed_fee
 * @property string $fee_bearer
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string $created_by_user_id
 * @property string|null $notes
 */
class PaymentMdrRate extends Model
{
    use HasFactory;

    public const PROVIDER_SANDBOX = 'sandbox';

    public const PROVIDER_MIDTRANS = 'midtrans';

    public const METHOD_QRIS = 'qris';

    public const METHOD_VA = 'va';

    public const METHOD_EWALLET = 'ewallet';

    public const METHOD_CARD_3DS = 'card_3ds';

    public const METHODS = [
        self::METHOD_QRIS,
        self::METHOD_VA,
        self::METHOD_EWALLET,
        self::METHOD_CARD_3DS,
    ];

    public const FEE_BEARER_MERCHANT = 'merchant';

    protected $fillable = [
        'outlet_id',
        'provider',
        'payment_method',
        'min_amount',
        'max_amount',
        'percent_rate',
        'fixed_fee',
        'fee_bearer',
        'effective_from',
        'effective_to',
        'created_by_user_id',
        'notes',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'percent_rate' => 'decimal:4',
        'fixed_fee' => 'decimal:2',
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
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
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
