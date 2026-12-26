<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupplierInvoiceItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierInvoiceItem */
class SupplierInvoiceItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'supplier_invoice_id' => (int) $this->supplier_invoice_id,
            'purchase_order_item_id' => (int) $this->purchase_order_item_id,
            'raw_material_id' => (int) $this->raw_material_id,
            'raw_material' => $this->whenLoaded('rawMaterial', fn () => $this->rawMaterial === null ? null : [
                'id' => (int) $this->rawMaterial->id,
                'sku' => $this->rawMaterial->sku,
                'name' => $this->rawMaterial->name,
                'base_unit_id' => $this->rawMaterial->base_unit_id,
                'is_active' => (bool) $this->rawMaterial->is_active,
                'is_deleted' => $this->rawMaterial->trashed(),
            ]),
            'billed_input_qty' => (string) $this->billed_input_qty,
            'po_unit_price_gross_snapshot' => (string) $this->po_unit_price_gross_snapshot,
            'billed_unit_price_gross' => (string) $this->billed_unit_price_gross,
            'line_discount_total' => (string) $this->line_discount_total,
            'line_net_before_tax' => (string) $this->line_net_before_tax,
            'line_tax_amount' => (string) $this->line_tax_amount,
            'line_total_gross' => (string) $this->line_total_gross,
            'line_capitalizable_cost_total' => (string) $this->line_capitalizable_cost_total,
            'price_variance' => (string) $this->price_variance,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
