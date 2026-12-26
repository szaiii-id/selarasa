<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupplierPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierPayment */
class SupplierPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'supplier_id' => (int) $this->supplier_id,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier === null ? null : [
                'id' => (int) $this->supplier->id,
                'code' => $this->supplier->code,
                'name' => $this->supplier->name,
            ]),
            'supplier_invoice_id' => (int) $this->supplier_invoice_id,
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null ? null : [
                'id' => (int) $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number,
                'status' => $this->invoice->status,
                'grand_total' => (string) $this->invoice->grand_total,
                'paid_amount' => (string) $this->invoice->paid_amount,
                'due_date' => $this->invoice->due_date->toDateString(),
            ]),
            'amount' => (string) $this->amount,
            'payment_method' => $this->payment_method,
            'payment_date' => $this->payment_date->toDateString(),
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'status' => $this->status,
            'idempotency_key' => $this->idempotency_key,
            'void_reason' => $this->void_reason,
            'created_by' => $this->created_by,
            'created_by_user' => $this->whenLoaded('createdBy', fn () => $this->createdBy === null ? null : [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ]),
            'voided_by' => $this->voided_by,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'version' => (int) $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
