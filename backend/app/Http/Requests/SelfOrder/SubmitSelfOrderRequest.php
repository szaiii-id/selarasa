<?php

declare(strict_types=1);

namespace App\Http\Requests\SelfOrder;

class SubmitSelfOrderRequest extends QuoteSelfOrderRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'expected_total' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
        ];
    }
}
