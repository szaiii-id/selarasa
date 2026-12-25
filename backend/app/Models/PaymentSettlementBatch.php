<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Imported provider settlement payout batch (PRD-SR-PAY-003 §4.8).
 *
 * @property int $id
 * @property int|null $outlet_id
 * @property string $provider
 * @property string $settlement_date
 * @property string $source_filename
 * @property string $file_sha256
 * @property string $provider_gross_total
 * @property string $provider_mdr_total
 * @property string $provider_net_total
 * @property int $matched_count
 * @property int $mismatch_count
 * @property string $uploaded_by_user_id
 */
class PaymentSettlementBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'provider',
        'settlement_date',
        'source_filename',
        'file_sha256',
        'provider_gross_total',
        'provider_mdr_total',
        'provider_net_total',
        'matched_count',
        'mismatch_count',
        'uploaded_by_user_id',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'provider_gross_total' => 'decimal:2',
        'provider_mdr_total' => 'decimal:2',
        'provider_net_total' => 'decimal:2',
        'matched_count' => 'integer',
        'mismatch_count' => 'integer',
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
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /**
     * @return HasMany<PaymentSettlementLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentSettlementLine::class, 'batch_id');
    }
}
