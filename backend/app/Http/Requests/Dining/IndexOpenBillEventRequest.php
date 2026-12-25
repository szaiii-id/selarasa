<?php

declare(strict_types=1);

namespace App\Http\Requests\Dining;

use App\Models\OpenBillEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexOpenBillEventRequest extends FormRequest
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
            'event_type' => ['nullable', 'string', Rule::in([
                OpenBillEvent::BILL_OPENED,
                OpenBillEvent::ROUND_FIRED,
                OpenBillEvent::ITEM_VOIDED,
                OpenBillEvent::TABLE_MOVED,
                OpenBillEvent::BILL_MERGED_OUT,
                OpenBillEvent::BILL_MERGED_IN,
                OpenBillEvent::PROFORMA_PRINTED,
                OpenBillEvent::PROFORMA_REPRINTED,
                OpenBillEvent::BILL_SETTLED,
                OpenBillEvent::BILL_CANCELLED,
                OpenBillEvent::BILL_FORCE_CANCELLED,
                OpenBillEvent::BILL_SPLIT_OUT,
                OpenBillEvent::BILL_SPLIT_IN,
            ])],
        ];
    }
}
