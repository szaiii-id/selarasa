<?php

declare(strict_types=1);

namespace App\Http\Requests\Outlet;

use Illuminate\Foundation\Http\FormRequest;

class UpdateUserOutletsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->roleValue() === 'admin';
    }

    public function rules(): array
    {
        return [
            'outlet_ids' => ['required', 'array', 'min:1'],
            'outlet_ids.*' => ['integer', 'exists:outlets,id'],
            'primary_outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $primary = $this->input('primary_outlet_id');
            $ids = $this->input('outlet_ids', []);

            if ($primary !== null && ! in_array($primary, $ids, true)) {
                $v->errors()->add('primary_outlet_id', 'primary_outlet_id must be a member of outlet_ids.');
            }
        });
    }
}
