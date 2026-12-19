<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserDetailResource extends JsonResource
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
            'joined_at' => $this->created_at ? $this->created_at->format('d M Y') : null,
            'account_age' => $this->created_at ? $this->created_at->diffForHumans() : null,
            'last_login_at' => $this->last_login_at ? $this->last_login_at->diffForHumans() : 'Never',
            'last_login_ip' => $this->last_login_ip ?? 'Unknown',
        ];
    }
}
