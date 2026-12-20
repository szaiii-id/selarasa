<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\StockMovement;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class StockMovementRequest extends FormRequest
{
    /**
     * Movement types accepted by the generic endpoint. REVERSAL is recorded
     * through its own endpoint (slice 4), never by hand.
     */
    public const MOVEMENT_TYPES = StockMovement::RECORDABLE_TYPES;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize input BEFORE validation runs.
     * - Trim whitespace on string fields.
     * - Uppercase movement_type so 'in' / 'In' / 'IN' all valid.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'movement_type' => $this->input('movement_type')
                ? strtoupper(trim($this->input('movement_type')))
                : $this->input('movement_type'),

            'reason' => $this->input('reason') !== null
                ? trim($this->input('reason'))
                : $this->input('reason'),

            'reference_id' => $this->input('reference_id') !== null
                ? trim($this->input('reference_id'))
                : $this->input('reference_id'),
        ]);
    }

    public function rules(): array
    {
        $type = $this->input('movement_type');
        $isAdjustment = in_array($type, StockMovement::ADJUSTMENT_TYPES, true);

        // ADJUSTMENT: signed delta -> may be negative, just not zero.
        // Everything else: magnitude only, the service applies the sign.
        $quantityRule = $isAdjustment ? 'not_in:0' : 'gt:0';

        return [
            'raw_material_id' => [
                'required',
                'integer',
                // Guard Soft Deletes: tidak boleh memodifikasi bahan yang sudah dihapus
                // Guard Active: hanya bahan aktif yang boleh dimutasi (sesuai PRD)
                Rule::exists('raw_materials', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],

            'movement_type' => [
                'required',
                Rule::in(self::MOVEMENT_TYPES),
            ],

            'quantity' => [
                'required_without:input_qty',
                'numeric',
                $quantityRule,
            ],

            'input_qty' => [
                'required_without:quantity',
                'numeric',
                $quantityRule,
                // One quantity source only: base-unit quantity or input unit.
                'prohibits:quantity',
            ],

            'input_unit_id' => [
                'nullable',
                'integer',
                Rule::exists('units', 'id')->where('is_active', true),
            ],

            'cost_input_mode' => [
                'nullable',
                Rule::in(['total', 'per_unit']),
                'required_with:gross_total_cost,unit_cost,discount_amount,allocated_extra_cost',
            ],

            'gross_total_cost' => [
                'nullable',
                'numeric',
                'min:0',
                'required_if:cost_input_mode,total',
            ],

            'unit_cost' => [
                'nullable',
                'numeric',
                'min:0',
                'required_if:cost_input_mode,per_unit',
            ],

            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'allocated_extra_cost' => ['nullable', 'numeric', 'min:0'],

            // Only meaningful for an anomalous PURCHASE_IN; the service
            // enforces it together with a >= 10 character reason.
            'anomaly_acknowledged' => ['sometimes', 'boolean'],

            'reason' => [
                'required',
                'string',
                'min:3',
                'max:255',
                // Tolak whitespace-only (mis. "   ") yang lolos dari `required`
                'not_regex:/^\s*$/',
            ],

            'reference_id' => [
                'nullable',
                'string',
                'max:100',
            ],
        ];
    }

    /**
     * Custom messages untuk validator.
     */
    public function messages(): array
    {
        return [
            // raw_material_id
            'raw_material_id.required' => 'You must select a raw material to adjust.',
            'raw_material_id.integer' => 'The raw material ID must be a valid number.',
            'raw_material_id.exists' => 'The selected raw material is invalid, inactive, or has been deleted.',

            // movement_type
            'movement_type.required' => 'The movement type is required.',
            'movement_type.in' => 'The movement type is not supported.',

            // quantity / input_qty
            'quantity.required_without' => 'Provide a quantity (or input_qty with an input unit).',
            'quantity.numeric' => 'The quantity must be a valid number.',
            'quantity.not_in' => 'The adjustment quantity cannot be zero. Specify a positive or negative delta.',
            'quantity.gt' => 'The quantity must be greater than zero.',
            'input_qty.required_without' => 'Provide an input quantity (or quantity in the base unit).',
            'input_qty.numeric' => 'The input quantity must be a valid number.',
            'input_qty.not_in' => 'The adjustment input quantity cannot be zero. Specify a positive or negative delta.',
            'input_qty.gt' => 'The input quantity must be greater than zero.',
            'input_qty.prohibits' => 'Send either quantity or input_qty, not both.',

            // input unit
            'input_unit_id.integer' => 'The input unit ID must be a valid number.',
            'input_unit_id.exists' => 'The selected input unit is invalid or inactive.',

            // cost fields
            'cost_input_mode.in' => 'The cost input mode must be total or per_unit.',
            'cost_input_mode.required_with' => 'Specify how the cost is entered (total or per_unit).',
            'gross_total_cost.numeric' => 'The gross cost must be a valid number.',
            'gross_total_cost.min' => 'The gross cost cannot be negative.',
            'gross_total_cost.required_if' => 'The gross total cost is required when the cost mode is total.',
            'unit_cost.numeric' => 'The unit cost must be a valid number.',
            'unit_cost.min' => 'The unit cost cannot be negative.',
            'unit_cost.required_if' => 'The unit cost is required when the cost mode is per_unit.',
            'discount_amount.numeric' => 'The discount must be a valid number.',
            'discount_amount.min' => 'The discount cannot be negative.',
            'allocated_extra_cost.numeric' => 'The allocated extra cost must be a valid number.',
            'allocated_extra_cost.min' => 'The allocated extra cost cannot be negative.',
            'anomaly_acknowledged.boolean' => 'The anomaly acknowledgement must be true or false.',

            // reason
            'reason.required' => 'You must provide a reason for this stock movement (e.g., Supplier Delivery, Spillage, Opname).',
            'reason.string' => 'The reason must be a valid text.',
            'reason.min' => 'The reason must be at least 3 characters long.',
            'reason.max' => 'The reason is too long (maximum 255 characters).',
            'reason.not_regex' => 'The reason cannot be empty or whitespace only.',

            // reference_id
            'reference_id.string' => 'The reference ID must be a valid text.',
            'reference_id.max' => 'The reference ID is too long (maximum 100 characters).',
        ];
    }

    /**
     * Override default failed validation behavior to return consistent JSON.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY)
        );
    }
}
