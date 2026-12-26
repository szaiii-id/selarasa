<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only audit event of a print job.
 */
class PrintJobEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const EVENT_CREATED = 'created';

    public const EVENT_PRINTED = 'printed';

    public const EVENT_FAILED = 'failed';

    public const EVENT_REPRINTED = 'reprinted';

    public const EVENT_DRAWER_OPENED = 'drawer_opened';

    public const EVENT_TEST_PRINTED = 'test_printed';

    protected $fillable = [
        'print_job_id',
        'event_type',
        'actor_id',
        'payload',
    ];

    protected $casts = [
        'print_job_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException('Print job events are append-only and cannot be updated.');
    }

    public function delete(): ?bool
    {
        throw new RuntimeException('Print job events are append-only and cannot be deleted.');
    }

    /**
     * @return BelongsTo<PrintJob, $this>
     */
    public function printJob(): BelongsTo
    {
        return $this->belongsTo(PrintJob::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
