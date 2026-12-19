<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\UnitConversion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUnitConversionRequest extends FormRequest
{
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
            'ingredient_id' => [
                'nullable',
                'integer',
                Rule::exists('raw_materials', 'id')->whereNull('deleted_at'),
            ],
            'from_unit_id' => [
                'required',
                'integer',
                Rule::exists('units', 'id'),
                Rule::unique('unit_conversions', 'from_unit_id')
                    ->where('to_unit_id', $this->input('to_unit_id'))
                    ->where(fn ($query) => $this->effectiveIngredientId() !== null
                        ? $query->where('ingredient_id', $this->effectiveIngredientId())
                        : $query->whereNull('ingredient_id'))
                    ->ignore($this->route('unit_conversion')),
            ],
            'to_unit_id' => [
                'required',
                'integer',
                'different:from_unit_id',
                Rule::exists('units', 'id'),
            ],
            'multiplier' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'lt:100000000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The unique rule must validate the scope the conversion will actually
     * have: an explicit ingredient_id wins, otherwise the current scope of
     * the conversion being updated (the field is optional on update).
     */
    private function effectiveIngredientId(): ?int
    {
        if ($this->has('ingredient_id')) {
            return $this->filled('ingredient_id') ? (int) $this->input('ingredient_id') : null;
        }

        $conversion = $this->route('unit_conversion');

        if ($conversion instanceof UnitConversion) {
            return $conversion->ingredient_id;
        }

        if ($conversion === null) {
            return null;
        }

        $ingredientId = UnitConversion::query()->whereKey($conversion)->value('ingredient_id');

        return $ingredientId === null ? null : (int) $ingredientId;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_unit_id.different' => 'The source and target unit must be different.',
            'multiplier.gt' => 'The multiplier must be greater than zero.',
            'multiplier.decimal' => 'The multiplier supports at most 4 decimal places.',
        ];
    }
}
