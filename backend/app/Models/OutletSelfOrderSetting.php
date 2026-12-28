<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $outlet_id
 * @property bool $self_order_enabled
 * @property bool $self_order_require_confirmation
 * @property int|null $self_order_sales_channel_id
 * @property int $max_pending_per_table
 * @property int $max_items_per_request
 * @property int $request_ttl_minutes
 * @property int $version
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class OutletSelfOrderSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'self_order_enabled',
        'self_order_require_confirmation',
        'self_order_sales_channel_id',
        'max_pending_per_table',
        'max_items_per_request',
        'request_ttl_minutes',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'self_order_enabled' => 'boolean',
        'self_order_require_confirmation' => 'boolean',
        'self_order_sales_channel_id' => 'integer',
        'max_pending_per_table' => 'integer',
        'max_items_per_request' => 'integer',
        'request_ttl_minutes' => 'integer',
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
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'self_order_sales_channel_id');
    }
}
