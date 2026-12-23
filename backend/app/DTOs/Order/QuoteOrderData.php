<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use InvalidArgumentException;

/**
 * Read-only quote request: the same cart shape as checkout, without the
 * expected_* anti-silent-charge values, payment or idempotency key.
 */
final readonly class QuoteOrderData
{
    /**
     * @param  list<CheckoutOrderItemData>  $items
     */
    public function __construct(
        public int $channelId,
        public array $items,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['channel_id', 'items'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        $items = [];

        foreach ((array) $data['items'] as $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException('Each order item must be an object.');
            }

            $items[] = CheckoutOrderItemData::fromArray($item);
        }

        return new self(
            channelId: (int) $data['channel_id'],
            items: $items,
        );
    }
}
