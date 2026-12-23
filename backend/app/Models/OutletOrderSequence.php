<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-outlet, per-business-date order number counter (atomic increment).
 *
 * @property int $outlet_id
 * @property string $business_date
 * @property int $last_value
 */
class OutletOrderSequence extends Model
{
    protected $fillable = [
        'outlet_id',
        'business_date',
        'last_value',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'last_value' => 'integer',
    ];
}
