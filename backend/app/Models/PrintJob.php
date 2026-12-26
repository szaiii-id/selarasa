<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Immutable rendered document snapshot queued for a thermal printer.
 *
 * @property int $id
 * @property string $batch_id
 * @property int $outlet_id
 * @property int|null $printer_id
 * @property string|null $printer_name_snapshot
 * @property string $station_key
 * @property string|null $station_name_snapshot
 * @property string $document_type
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property string|null $reference_number
 * @property int|null $source_job_id
 * @property bool $is_reprint
 * @property int $copy_number
 * @property string|null $reprint_reason
 * @property string|null $requested_by
 * @property string|null $approved_by
 * @property string|null $idempotency_key
 * @property string $status
 * @property int $chars_per_line
 * @property array<string, mixed> $payload
 * @property string $content_base64
 * @property string $content_sha256
 * @property int $byte_length
 * @property int $attempts
 * @property string|null $error_code
 * @property string|null $error_message
 * @property Carbon|null $printed_at
 */
class PrintJob extends Model
{
    use HasFactory;

    public const TYPE_RECEIPT = 'receipt';

    public const TYPE_KOT = 'kot';

    public const TYPE_PROFORMA = 'proforma';

    public const TYPE_VOID = 'void';

    public const TYPE_SHIFT_REPORT = 'shift_report';

    public const TYPE_OPEN_DRAWER = 'open_drawer';

    public const TYPE_TEST_PRINT = 'test_print';

    public const DOCUMENT_TYPES = [
        self::TYPE_RECEIPT,
        self::TYPE_KOT,
        self::TYPE_PROFORMA,
        self::TYPE_VOID,
        self::TYPE_SHIFT_REPORT,
        self::TYPE_OPEN_DRAWER,
        self::TYPE_TEST_PRINT,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PRINTED,
        self::STATUS_FAILED,
    ];

    public const MAX_BYTES = 262144;

    protected $fillable = [
        'batch_id',
        'outlet_id',
        'printer_id',
        'printer_name_snapshot',
        'station_key',
        'station_name_snapshot',
        'document_type',
        'reference_type',
        'reference_id',
        'reference_number',
        'source_job_id',
        'is_reprint',
        'copy_number',
        'reprint_reason',
        'requested_by',
        'approved_by',
        'idempotency_key',
        'status',
        'chars_per_line',
        'payload',
        'content_base64',
        'content_sha256',
        'byte_length',
        'attempts',
        'error_code',
        'error_message',
        'printed_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'printer_id' => 'integer',
        'reference_id' => 'integer',
        'source_job_id' => 'integer',
        'is_reprint' => 'boolean',
        'copy_number' => 'integer',
        'chars_per_line' => 'integer',
        'payload' => 'array',
        'byte_length' => 'integer',
        'attempts' => 'integer',
        'printed_at' => 'datetime',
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
    public function printer(): BelongsTo
    {
        return $this->belongsTo(OutletPrinter::class, 'printer_id');
    }

    /**
     * @return BelongsTo<PrintJob, $this>
     */
    public function sourceJob(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class, 'source_job_id');
    }

    /**
     * @return HasMany<PrintJobEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PrintJobEvent::class)->orderBy('id');
    }

    /**
     * @return HasMany<PrintJob, $this>
     */
    public function reprints(): HasMany
    {
        return $this->hasMany(PrintJob::class, 'source_job_id');
    }
}
