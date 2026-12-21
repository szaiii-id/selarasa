<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\ModifierRecipeRule;
use App\Support\BcMath;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateModifierRulesRequest extends FormRequest
{
    private const QTY_PATTERN = '/^\d{1,14}(\.\d{1,4})?$/';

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
            'expected_version' => ['required', 'integer', 'min:0'],
            'rules' => ['present', 'array', 'max:20'],
            'rules.*.action' => ['required', Rule::in(ModifierRecipeRule::ACTIONS)],
            'rules.*.target_raw_material_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('raw_materials', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'rules.*.replacement_raw_material_id' => [
                'nullable',
                'integer',
                Rule::exists('raw_materials', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'rules.*.qty' => ['nullable', 'string', 'regex:'.self::QTY_PATTERN],
            'rules.*.unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rules = $this->input('rules');

            if (! is_array($rules)) {
                return;
            }

            foreach ($rules as $index => $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $action = $rule['action'] ?? null;
                $qty = $rule['qty'] ?? null;
                $unitId = $rule['unit_id'] ?? null;
                $replacementId = $rule['replacement_raw_material_id'] ?? null;
                $targetId = $rule['target_raw_material_id'] ?? null;

                if (is_string($qty) && preg_match(self::QTY_PATTERN, $qty) === 1 && BcMath::isZero($qty)) {
                    $validator->errors()->add("rules.{$index}.qty", 'The quantity must be greater than zero.');
                }

                if ($action === 'REMOVE') {
                    if ($replacementId !== null) {
                        $validator->errors()->add("rules.{$index}.replacement_raw_material_id", 'A REMOVE rule cannot define a replacement material.');
                    }

                    if ($qty !== null || $unitId !== null) {
                        $validator->errors()->add("rules.{$index}.qty", 'A REMOVE rule cannot define a quantity or unit.');
                    }

                    continue;
                }

                if ($action === 'REPLACE') {
                    if ($replacementId === null) {
                        $validator->errors()->add("rules.{$index}.replacement_raw_material_id", 'A REPLACE rule requires a replacement material.');
                    } elseif ($targetId !== null && (int) $replacementId === (int) $targetId) {
                        $validator->errors()->add("rules.{$index}.replacement_raw_material_id", 'The replacement material must differ from the target.');
                    }

                    if (($qty === null) !== ($unitId === null)) {
                        $validator->errors()->add("rules.{$index}.qty", 'A REPLACE rule must define both quantity and unit, or neither to inherit the target quantity.');
                    }

                    continue;
                }

                if ($action === 'SCALE') {
                    if ($qty === null) {
                        $validator->errors()->add("rules.{$index}.qty", 'A SCALE rule requires a scale factor.');
                    }

                    if ($unitId !== null) {
                        $validator->errors()->add("rules.{$index}.unit_id", 'A SCALE rule cannot define a unit.');
                    }

                    if ($replacementId !== null) {
                        $validator->errors()->add("rules.{$index}.replacement_raw_material_id", 'A SCALE rule cannot define a replacement material.');
                    }

                    continue;
                }

                if ($action === 'ADD') {
                    if ($qty === null) {
                        $validator->errors()->add("rules.{$index}.qty", 'An ADD rule requires a quantity.');
                    }

                    if ($unitId === null) {
                        $validator->errors()->add("rules.{$index}.unit_id", 'An ADD rule requires a unit.');
                    }

                    if ($replacementId !== null) {
                        $validator->errors()->add("rules.{$index}.replacement_raw_material_id", 'An ADD rule cannot define a replacement material.');
                    }
                }
            }
        });
    }
}
