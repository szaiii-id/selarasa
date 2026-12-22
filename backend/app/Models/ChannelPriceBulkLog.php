<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only audit entry of one bulk copy & markup execution.
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $source_ref
 * @property int $target_sales_channel_id
 * @property string $idempotency_key
 * @property string $request_fingerprint
 * @property array<string, mixed> $parameters_json
 * @property array<string, mixed> $summary_json
 * @property string $reason
 * @property string $executed_by
 */
class ChannelPriceBulkLog extends Model
{
    use HasFactory;

    /**
     * The log is append-only: only created_at is relevant.
     */
    const UPDATED_AT = null;

    protected $fillable = [
        'outlet_id',
        'source_ref',
        'target_sales_channel_id',
        'idempotency_key',
        'request_fingerprint',
        'parameters_json',
        'summary_json',
        'reason',
        'executed_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'target_sales_channel_id' => 'integer',
        'parameters_json' => 'array',
        'summary_json' => 'array',
        'created_at' => 'datetime',
    ];

    // ==========================================
    // IMMUTABILITY GUARDS
    // ==========================================

    /**
     * Block updates at the model level. A correction is a new bulk execution.
     *
     * @throws RuntimeException
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException(
            'Bulk pricing logs are immutable and cannot be updated. '.
            'Run a new bulk pricing execution to change prices.'
        );
    }

    /**
     * Block deletes at the model level. The audit trail must be preserved.
     *
     * @throws RuntimeException
     */
    public function delete(): ?bool
    {
        throw new RuntimeException(
            'Bulk pricing logs are immutable and cannot be deleted. '.
            'The audit trail must be preserved for traceability.'
        );
    }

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
    public function targetSalesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'target_sales_channel_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function executedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }
}
