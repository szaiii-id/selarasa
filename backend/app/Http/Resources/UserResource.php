<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'role' => $this->role,
            'is_active' => $this->is_active,
            'joined_at' => $this->created_at ? $this->created_at->format('Y-m-d') : null,
            'pin_code' => $this->when(
                ! in_array('pin_code', $this->resource->getHidden()),
                $this->pin_code
            ),
        ];
    }
}
