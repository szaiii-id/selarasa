<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Supplier */
class SupplierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewFull = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        $payload = [
            'id' => (int) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'contact_person' => $this->contact_person,
            'phone' => $this->phone,
            'email' => $this->email,
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($canViewFull) {
            $payload['address'] = $this->address;
            $payload['npwp'] = $this->npwp;
            $payload['payment_terms_days'] = (int) $this->payment_terms_days;
            $payload['bank_name'] = $this->bank_name;
            $payload['bank_account_number'] = $this->bank_account_number;
            $payload['bank_account_holder'] = $this->bank_account_holder;
            $payload['notes'] = $this->notes;
            $payload['items'] = $this->whenLoaded('items', fn () => SupplierItemResource::collection($this->items)->resolve($request));
        }

        return $payload;
    }
}
