<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OrderPayment;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentRefund
 */
class PaymentRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $intent = $this->relationLoaded('paymentIntent') ? $this->paymentIntent : null;
        $orderPayment = $this->relationLoaded('orderPayment') ? $this->orderPayment : null;
        $paymentMethod = $orderPayment instanceof OrderPayment
            ? $orderPayment->payment_method
            : ($intent instanceof PaymentIntent ? $intent->payment_method : null);
        $routing = $this->resolution_mode === PaymentRefund::RESOLUTION_MANUAL
            || $this->provider === PaymentRefund::PROVIDER_MANUAL
            || $this->status === PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED
            || $this->failure_code === 'va_refund_manual'
            || ($paymentMethod === 'va' && $this->resolution_mode !== PaymentRefund::RESOLUTION_API)
            ? 'manual'
            : 'gateway';

        return [
            'uuid' => $this->uuid,
            'outlet_id' => $this->outlet_id,
            'payment_intent_id' => $this->payment_intent_id,
            'order_payment_id' => $this->order_payment_id,
            'payment_intent_uuid' => $this->whenLoaded('paymentIntent', fn () => $this->paymentIntent?->uuid),
            'order_id' => $this->order_id,
            'payment_method' => $paymentMethod,
            'channel_provider' => $intent?->channel_provider,
            'refund_routing' => $routing,
            'provider' => $this->provider,
            'refund_type' => $this->refund_type,
            'amount' => $this->amount,
            'reason' => $this->reason,
            'status' => $this->status,
            'resolution_mode' => $this->resolution_mode,
            'refund_key' => $this->refund_key,
            'provider_refund_id' => $this->provider_refund_id,
            'requested_by_user_id' => $this->requested_by_user_id,
            'approved_by_user_id' => $this->approved_by_user_id,
            'manual_reference' => $this->manual_reference,
            'manual_settled_at' => $this->manual_settled_at?->toIso8601String(),
            'manual_settled_by_user_id' => $this->manual_settled_by_user_id,
            'manual_note' => $this->manual_note,
            'failure_code' => $this->failure_code,
            'failure_message' => $this->failure_message,
            'sync_attempts' => (int) $this->sync_attempts,
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'succeeded_at' => $this->succeeded_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn (): array => $this->items
                ->map(static fn (PaymentRefundItem $item): array => [
                    'id' => $item->id,
                    'order_item_id' => $item->order_item_id,
                    'quantity' => $item->quantity,
                    'amount' => $item->amount,
                ])
                ->all()),
        ];
    }
}
