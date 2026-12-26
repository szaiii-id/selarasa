<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Actionable review item or informational audit trail produced by offline
 * order sync (PRD-SR-OFF-001).
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $order_id
 * @property int|null $pos_device_id
 * @property string $severity
 * @property string $issue_type
 * @property string $status
 * @property array<string, mixed> $details
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $resolution_note
 */
class OfflineSyncIssue extends Model
{
    public const SEVERITY_INFO = 'info';

    public const SEVERITY_NEEDS_REVIEW = 'needs_review';

    public const TYPE_STOCK_SHORTAGE_DEFERRED = 'stock_shortage_deferred';

    public const TYPE_BASELINE_BLOCKED_DEFERRED = 'baseline_blocked_deferred';

    public const TYPE_PRICE_MISMATCH = 'price_mismatch';

    public const TYPE_LATE_AFTER_SHIFT_CLOSE = 'late_after_shift_close';

    public const TYPE_CATALOG_ITEM_MISSING = 'catalog_item_missing';

    public const TYPE_CLOCK_SKEW_DETECTED = 'clock_skew_detected';

    public const TYPE_KDS_SUPPRESSED = 'kds_suppressed';

    public const TYPE_INACTIVE_OUTLET_OVERRIDE = 'inactive_outlet_override';

    public const TYPE_DEACTIVATED_DEVICE_OVERRIDE = 'deactivated_device_override';

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_IGNORED_INFO = 'ignored_info';

    public const TYPES = [
        self::TYPE_STOCK_SHORTAGE_DEFERRED,
        self::TYPE_BASELINE_BLOCKED_DEFERRED,
        self::TYPE_PRICE_MISMATCH,
        self::TYPE_LATE_AFTER_SHIFT_CLOSE,
        self::TYPE_CATALOG_ITEM_MISSING,
        self::TYPE_CLOCK_SKEW_DETECTED,
        self::TYPE_KDS_SUPPRESSED,
        self::TYPE_INACTIVE_OUTLET_OVERRIDE,
        self::TYPE_DEACTIVATED_DEVICE_OVERRIDE,
    ];

    public const DEFERRED_TYPES = [
        self::TYPE_STOCK_SHORTAGE_DEFERRED,
        self::TYPE_BASELINE_BLOCKED_DEFERRED,
    ];

    public const INFO_TYPES = [
        self::TYPE_CLOCK_SKEW_DETECTED,
        self::TYPE_KDS_SUPPRESSED,
    ];

    protected $fillable = [
        'outlet_id',
        'order_id',
        'pos_device_id',
        'severity',
        'issue_type',
        'status',
        'details',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'order_id' => 'integer',
        'pos_device_id' => 'integer',
        'details' => 'array',
        'resolved_at' => 'datetime',
    ];

    public static function severityForType(string $issueType): string
    {
        return in_array($issueType, self::INFO_TYPES, true)
            ? self::SEVERITY_INFO
            : self::SEVERITY_NEEDS_REVIEW;
    }

    public function isDeferredType(): bool
    {
        return in_array($this->issue_type, self::DEFERRED_TYPES, true);
    }

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<PosDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'pos_device_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
