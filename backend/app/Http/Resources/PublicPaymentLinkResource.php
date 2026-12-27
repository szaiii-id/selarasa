<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public payment-link page payload. Exposes only safe payment instructions and
 * never token hashes, provider credentials, QR strings, or card PAN/CVV.
 *
 * @mixin PaymentLink
 */
class PublicPaymentLinkResource extends JsonResource
{
    /**
     * @param  list<array<string, mixed>>  $channels
     * @param  list<string>  $allowedChannels
     */
    public function __construct(
        PaymentLink $resource,
        private readonly array $channels,
        private readonly array $allowedChannels = [],
        private readonly ?PaymentIntent $activeIntent = null,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status,
            'amount' => $this->amount,
            'customer_label' => $this->customer_label,
            'fulfillment_mode' => $this->fulfillment_mode,
            'expires_at' => $this->expires_at->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'allowed_channels' => $this->allowedChannels,
            'channels' => $this->channels,
            'outlet' => [
                'name' => $this->whenLoaded('outlet', fn () => $this->outlet instanceof Outlet ? $this->outlet->name : null),
            ],
            'order' => [
                'order_number' => $this->whenLoaded('order', fn () => $this->order instanceof Order ? $this->order->order_number : null),
                'status' => $this->whenLoaded('order', fn () => $this->order instanceof Order ? $this->order->status : null),
            ],
            'active_intent' => $this->activeIntent instanceof PaymentIntent
                ? (new PublicPaymentIntentResource($this->activeIntent))->toArray($request)
                : null,
        ];
    }
}
