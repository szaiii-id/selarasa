<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventorySetting extends Model
{
    use HasFactory;

    public const DEFAULT_COST_VARIANCE_THRESHOLD_PERCENT = '30.00';

    protected $fillable = [
        'outlet_id',
        'cost_variance_threshold_percent',
    ];

    protected $casts = [
        'cost_variance_threshold_percent' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }
}
