<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeRevisionDetailResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Revision detail: metadata, the rupiah-free snapshot and the composition
 * diff against the previous version. Safe for every role that may read it.
 *
 * @mixin RecipeRevisionDetailResult
 */
class RecipeRevisionDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RecipeRevisionDetailResult $detail */
        $detail = $this->resource;
        $revision = $detail->revision;

        return [
            ...(new RecipeRevisionResource($revision))->resolve($request),
            'source_variant_id' => $revision->source_variant_id,
            'items_snapshot' => $revision->items_snapshot,
            'diff' => [
                'added' => $detail->added,
                'removed' => $detail->removed,
                'changed' => $detail->changed,
            ],
        ];
    }
}
