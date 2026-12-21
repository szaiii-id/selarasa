<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ModifierRecipeRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One modifier recipe rule. It carries no cost: only ids, names and the
 * transformation shape, so it is safe for the inventory role too.
 *
 * @mixin ModifierRecipeRule
 */
class ModifierRecipeRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'target_raw_material_id' => $this->target_raw_material_id,
            'target_raw_material_name' => $this->whenLoaded(
                'targetRawMaterial',
                fn (): ?string => $this->targetRawMaterial?->name,
            ),
            'replacement_raw_material_id' => $this->replacement_raw_material_id,
            'replacement_raw_material_name' => $this->whenLoaded(
                'replacementRawMaterial',
                fn (): ?string => $this->replacementRawMaterial?->name,
            ),
            'qty' => $this->qty,
            'unit_id' => $this->unit_id,
            'unit_code' => $this->whenLoaded('unit', fn (): ?string => $this->unit?->code),
        ];
    }
}
