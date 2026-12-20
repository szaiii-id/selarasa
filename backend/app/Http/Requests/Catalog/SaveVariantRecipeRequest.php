<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Http\Requests\Catalog\Concerns\ValidatesRecipeItems;
use Illuminate\Foundation\Http\FormRequest;

class SaveVariantRecipeRequest extends FormRequest
{
    use ValidatesRecipeItems;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->recipeItemRules(),
            'expected_version' => ['required', 'integer', 'min:0'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->recipeItemMessages();
    }
}
