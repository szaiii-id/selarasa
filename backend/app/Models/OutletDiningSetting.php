<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Open Bill / dining policy per outlet.
 *
 * @property int $outlet_id
 * @property bool $enforce_stock_soft_check
 * @property bool $require_pin_for_reprint
 * @property bool $allow_hold_without_table
 * @property int $version
 */
class OutletDiningSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'enforce_stock_soft_check',
        'require_pin_for_reprint',
        'allow_hold_without_table',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'enforce_stock_soft_check' => 'boolean',
        'require_pin_for_reprint' => 'boolean',
        'allow_hold_without_table' => 'boolean',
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
