<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-outlet payment policy (PRD-SR-PAY-002).
 *
 * @property int $outlet_id
 * @property string $cash_rounding_mode
 * @property list<string> $enabled_payment_methods
 * @property bool $require_reference_for_edc
 * @property bool $require_reference_for_transfer
 * @property int $max_split_payments
 * @property int $version
 */
class OutletPaymentSetting extends Model
{
    use HasFactory;

    public const ROUNDING_NONE = 'none';

    public const ROUNDING_NEAREST_100 = 'nearest_100';

    public const ROUNDING_NEAREST_500 = 'nearest_500';

    public const ROUNDING_DOWN_100 = 'down_100';

    public const ROUNDING_DOWN_500 = 'down_500';

    public const ROUNDING_MODES = [
        self::ROUNDING_NONE,
        self::ROUNDING_NEAREST_100,
        self::ROUNDING_NEAREST_500,
        self::ROUNDING_DOWN_100,
        self::ROUNDING_DOWN_500,
    ];

    /** Methods usable on direct channels; `external_aggregator` is implicit for aggregators. */
    public const DIRECT_METHODS = ['cash', 'qris', 'edc_debit', 'edc_credit', 'bank_transfer'];

    public const METHOD_CASH = 'cash';

    protected $fillable = [
        'outlet_id',
        'cash_rounding_mode',
        'enabled_payment_methods',
        'require_reference_for_edc',
        'require_reference_for_transfer',
        'max_split_payments',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'enabled_payment_methods' => 'array',
        'require_reference_for_edc' => 'boolean',
        'require_reference_for_transfer' => 'boolean',
        'max_split_payments' => 'integer',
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
