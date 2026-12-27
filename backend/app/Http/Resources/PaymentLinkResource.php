<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Staff view of an off-shift remote payment link. Never exposes token_hash or
 * the plaintext token except once at creation/reissue.
 *
 * @mixin PaymentLink
 */
class PaymentLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $order = $this->relationLoaded('order') ? $this->order : null;
        if (! $order instanceof Order) {
            $order = null;
        }

        $orderData = $order instanceof Order ? [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'grand_total' => $order->grand_total,
            'paid_amount' => $order->paid_amount,
            'remaining_amount' => $order->remaining_amount,
            'is_remote_order' => (bool) $order->is_remote_order,
            'suppress_kds' => (bool) $order->suppress_kds,
            'kds_released_at' => $order->kds_released_at?->toIso8601String(),
            'inventory_deduction_status' => $order->inventory_deduction_status,
            'sync_review_status' => $order->sync_review_status,
            'completed_at' => $order->completed_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'cancel_reason' => $order->cancel_reason,
            'items' => $order->relationLoaded('items')
                ? $order->items->map(static fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'product_name' => $item->product_name_snapshot,
                    'variant_name' => $item->variant_name_snapshot,
                    'sku' => $item->sku_snapshot,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_subtotal' => $item->line_subtotal,
                ])->all()
                : [],
        ] : null;

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'order_id' => $this->order_id,
            'status' => $this->status,
            'amount' => $this->amount,
            'allowed_channels' => $this->allowed_channels ?? [],
            'customer_label' => $this->customer_label,
            'fulfillment_mode' => $this->fulfillment_mode,
            'expires_at' => $this->expires_at->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'created_by' => $this->created_by,
            'cancelled_by' => $this->cancelled_by,
            'can_reissue' => $this->status === PaymentLink::STATUS_EXPIRED,
            'can_cancel' => $this->status === PaymentLink::STATUS_ACTIVE,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
            'order' => $orderData,
            'intents' => $this->whenLoaded('intents', fn (): array => $this->intents
                ->sortByDesc('id')
                ->map(static fn (PaymentIntent $intent): array => (new PaymentIntentBackOfficeResource($intent))->toArray(new Request))
                ->values()
                ->all()),
            'events' => $this->whenLoaded('events', fn (): array => $this->events
                ->sortBy('id')
                ->map(static fn (PaymentChannelEvent $event): array => [
                    'id' => $event->id,
                    'event_type' => $event->event_type,
                    'payment_intent_id' => $event->payment_intent_id,
                    'order_id' => $event->order_id,
                    'actor_id' => $event->actor_id,
                    'payload' => $event->payload,
                    'created_at' => $event->created_at->toIso8601String(),
                ])
                ->values()
                ->all()),
        ];
    }
}
