<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Rules of one modifier option together with the version they belong to, so
 * the client can send it back as expected_version on the next write.
 *
 * @mixin ModifierOption
 */
class ModifierRulesResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'modifier_option_id' => $this->id,
            'modifier_group_id' => $this->modifier_group_id,
            'name' => $this->name,
            'version' => $this->version,
            'rules' => ModifierRecipeRuleResource::collection($this->whenLoaded('rules')),
        ];
    }
}
