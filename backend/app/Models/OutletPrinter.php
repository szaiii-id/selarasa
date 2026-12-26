<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Thermal printer registered for one outlet (PRD-SR-PRT-001).
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $name
 * @property string $connection_type
 * @property string|null $host
 * @property int|null $port
 * @property string|null $usb_path
 * @property int $chars_per_line
 * @property bool $supports_cash_drawer
 * @property bool $is_active
 * @property int $version
 * @property string|null $updated_by
 */
class OutletPrinter extends Model
{
    use HasFactory;

    public const CONNECTION_NETWORK = 'network';

    public const CONNECTION_USB = 'usb';

    public const CONNECTION_TYPES = [
        self::CONNECTION_NETWORK,
        self::CONNECTION_USB,
    ];

    public const CHARS_PER_LINE_32 = 32;

    public const CHARS_PER_LINE_42 = 42;

    public const CHARS_PER_LINE_48 = 48;

    public const CHARS_PER_LINE_OPTIONS = [
        self::CHARS_PER_LINE_32,
        self::CHARS_PER_LINE_42,
        self::CHARS_PER_LINE_48,
    ];

    protected $fillable = [
        'outlet_id',
        'name',
        'connection_type',
        'host',
        'port',
        'usb_path',
        'chars_per_line',
        'supports_cash_drawer',
        'is_active',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'port' => 'integer',
        'chars_per_line' => 'integer',
        'supports_cash_drawer' => 'boolean',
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
     * @return HasMany<PrintStationRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(PrintStationRoute::class, 'printer_id');
    }

    /**
     * @return HasMany<PrintJob, $this>
     */
    public function printJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class, 'printer_id');
    }
}
