<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

/**
 * Bulk pricing execution: the simulation payload plus a reason and the
 * Idempotency-Key header that makes retries safe.
 */
class ExecuteBulkPricingRequest extends SimulateBulkPricingRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'reason' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
    }
}
