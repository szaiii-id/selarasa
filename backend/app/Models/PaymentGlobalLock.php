<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Concrete serialization row for global payment aggregates
 * (PRD-SR-PAY-003 §4.1 / DL-PAY3-08).
 *
 * Application write paths must lock the referenced row with FOR UPDATE
 * instead of session advisory locks so PgBouncer transaction pooling stays
 * safe.
 *
 * @property string $scope_key
 * @property string|null $description
 * @property Carbon $updated_at
 */
class PaymentGlobalLock extends Model
{
    public const SCOPE_MDR_RATES_GLOBAL = 'mdr_rates_global';

    public const CREATED_AT = null;

    protected $table = 'payment_global_locks';

    protected $primaryKey = 'scope_key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'scope_key',
        'description',
        'updated_at',
    ];

    protected $casts = [
        'updated_at' => 'datetime',
    ];
}
