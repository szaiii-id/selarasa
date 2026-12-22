<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-outlet configuration of one sales channel.
 *
 * Disabling a channel only flips is_active: its prices stay untouched and
 * become active again when the channel is reopened.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $sales_channel_id
 * @property bool $is_active
 * @property string $commission_percent
 * @property string $tax_rate_percent
 * @property string $service_charge_rate_percent
 * @property bool $tax_inclusive
 * @property bool $service_charge_taxable
 * @property int $version
 * @property string|null $updated_by
 */
class OutletSalesChannel extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'sales_channel_id',
        'is_active',
        'commission_percent',
        'tax_rate_percent',
        'service_charge_rate_percent',
        'tax_inclusive',
        'service_charge_taxable',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'sales_channel_id' => 'integer',
        'is_active' => 'boolean',
        'commission_percent' => 'decimal:2',
        'tax_rate_percent' => 'decimal:2',
        'service_charge_rate_percent' => 'decimal:2',
        'tax_inclusive' => 'boolean',
        'service_charge_taxable' => 'boolean',
        'version' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
