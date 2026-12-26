<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * KDS station/display configuration for one outlet (PRD-SR-KDS-001 v1.1).
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $code
 * @property string $name
 * @property string $role
 * @property int|null $linked_printer_id
 * @property int $warning_minutes
 * @property int $overdue_minutes
 * @property int $recall_window_minutes
 * @property bool $sound_enabled
 * @property bool $is_default_for_role
 * @property bool $is_active
 * @property int $version
 */
class KdsStation extends Model
{
    use HasFactory;

    public const ROLE_KITCHEN = 'kitchen';

    public const ROLE_BAR = 'bar';

    public const ROLE_CHECKER = 'checker';

    public const ROLES = [
        self::ROLE_KITCHEN,
        self::ROLE_BAR,
        self::ROLE_CHECKER,
    ];

    public const PRODUCTION_ROLES = [
        self::ROLE_KITCHEN,
        self::ROLE_BAR,
    ];

    protected $fillable = [
        'outlet_id',
        'code',
        'name',
        'role',
        'linked_printer_id',
        'warning_minutes',
        'overdue_minutes',
        'recall_window_minutes',
        'sound_enabled',
        'is_default_for_role',
        'is_active',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'linked_printer_id' => 'integer',
        'warning_minutes' => 'integer',
        'overdue_minutes' => 'integer',
        'recall_window_minutes' => 'integer',
        'sound_enabled' => 'boolean',
        'is_default_for_role' => 'boolean',
        'is_active' => 'boolean',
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
     * @return BelongsTo<OutletPrinter, $this>
     */
    public function linkedPrinter(): BelongsTo
    {
        return $this->belongsTo(OutletPrinter::class, 'linked_printer_id');
    }

    /**
     * @return HasMany<KdsStationRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(KdsStationRoute::class, 'station_id');
    }

    /**
     * @return HasMany<KdsTicket, $this>
     */
    public function tickets(): HasMany
    {
        return $this->hasMany(KdsTicket::class, 'station_id');
    }

    public function isProduction(): bool
    {
        return in_array($this->role, self::PRODUCTION_ROLES, true);
    }
}
