<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\VariantRecipeRevision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of a variant's revision history. The snapshot is intentionally
 * not part of the list payload; open the detail for it.
 *
 * @mixin VariantRecipeRevision
 */
class RecipeRevisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'change_type' => $this->change_type,
            'reason' => $this->reason,
            'changed_by' => $this->changed_by,
            'changed_by_name' => $this->changedBy?->name,
            'source_version' => $this->source_version,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
