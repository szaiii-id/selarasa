<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Order\QuoteOrderResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Server-computed quote for the POS payment drawer. Never contains HPP,
 * commission or payout figures.
 *
 * @mixin QuoteOrderResult
 */
class QuoteOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'channel' => [
                'id' => $this->channel->id,
                'code' => $this->channel->code,
                'name' => $this->channel->name,
                'type' => $this->channel->channel_type,
            ],
            'channel_config_hash' => $this->channelConfigHash,
            'tax_inclusive' => (bool) $this->channelConfig->tax_inclusive,
            'subtotal_amount' => $this->pricing->subtotalAmount,
            'service_charge_amount' => $this->pricing->serviceChargeAmount,
            'item_tax_amount' => $this->pricing->itemTaxAmount,
            'service_charge_tax_amount' => $this->pricing->serviceChargeTaxAmount,
            'tax_amount' => $this->pricing->taxAmount,
            'rounding_amount' => $this->pricing->roundingAmount,
            'grand_total' => $this->pricing->grandTotal,
            'payment_policy' => $this->paymentPolicy,
            'full_cash_rounding_preview' => $this->fullCashRoundingPreview,
            'items' => array_map(fn (array $prepared, int $index): array => [
                'variant_id' => (int) $prepared['variant']->id,
                'product_name' => (string) $prepared['product']->name,
                'variant_name' => (string) $prepared['variant']->name,
                'quantity' => (int) $prepared['item']->quantity,
                'unit_base_price' => $prepared['unit_base_price'],
                'unit_modifiers_total' => $prepared['unit_modifiers_total'],
                'unit_price' => $prepared['unit_price'],
                'line_subtotal' => $this->pricing->lines[$index]->lineSubtotal,
                'modifiers' => array_map(static fn (array $modifier): array => [
                    'modifier_option_id' => $modifier['option_id'],
                    'group_name' => $modifier['group_name'],
                    'option_name' => $modifier['option_name'],
                    'price_delta' => $modifier['price_delta'],
                ], $prepared['selected_modifiers']),
            ], $this->items, array_keys($this->items)),
        ];
    }
}
