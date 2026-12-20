<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Immutable snapshot of one recipe revision of a product variant.
 */
class VariantRecipeRevision extends Model
{
    use HasFactory;

    /**
     * The revision log is append-only: only created_at is relevant.
     */
    const UPDATED_AT = null;

    /**
     * Whitelist of change types - single source of truth, mirroring the
     * variant_recipe_revisions_change_type_check constraint.
     */
    public const CHANGE_TYPES = ['create', 'update', 'copy', 'clear'];

    protected $fillable = [
        'product_variant_id',
        'version',
        'change_type',
        'reason',
        'source_variant_id',
        'source_version',
        'items_snapshot',
        'changed_by',
    ];

    protected $casts = [
        'product_variant_id' => 'integer',
        'version' => 'integer',
        'source_variant_id' => 'integer',
        'source_version' => 'integer',
        'items_snapshot' => 'array',
        'created_at' => 'datetime',
    ];

    // ==========================================
    // IMMUTABILITY GUARDS
    // ==========================================

    /**
     * Block updates at the model level. Corrections are new revisions.
     *
     * @throws RuntimeException
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException(
            'Recipe revisions are immutable and cannot be updated. '.
            'Create a new revision to correct the recipe instead.'
        );
    }

    /**
     * Block deletes at the model level. The history must be preserved.
     *
     * @throws RuntimeException
     */
    public function delete(): ?bool
    {
        throw new RuntimeException(
            'Recipe revisions are immutable and cannot be deleted. '.
            'The revision history must be preserved for traceability.'
        );
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /**
     * Variant this revision was copied from, when change_type is "copy".
     *
     * @return BelongsTo<ProductVariant, $this>
     */
    public function sourceVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'source_variant_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
