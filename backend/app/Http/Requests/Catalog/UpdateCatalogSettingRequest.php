<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\OutletCatalogSetting;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCatalogSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', OutletCatalogSetting::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Strict decimal form: no scientific notation, no more than two
            // decimals, and within the range the database constraint allows.
            'target_food_cost_percent' => [
                'required',
                'numeric',
                'between:0.01,100',
                'regex:/^\d{1,3}(\.\d{1,2})?$/',
            ],
        ];
    }
}
