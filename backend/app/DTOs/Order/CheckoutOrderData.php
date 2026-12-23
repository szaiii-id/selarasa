<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use InvalidArgumentException;

/**
 * Validated checkout request payload (PRD-SR-ORD-001 §8).
 *
 * Basic structural validation still happens at the service boundary; the
 * client's money values are only kept for anti-silent-charge comparisons and
 * are never used to compute the bill.
 */
final readonly class CheckoutOrderData
{
    /**
     * @param  list<CheckoutOrderItemData>  $items
     */
    public function __construct(
        public int $channelId,
        public string $expectedChannelConfigHash,
        public string $expectedGrandTotal,
        public array $items,
        public CheckoutPaymentData $payment,
        public ?string $customerNote = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['channel_id', 'expected_channel_config_hash', 'expected_grand_total', 'items', 'payment'] as $field) {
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

        if (! is_array($data['payment'])) {
            throw new InvalidArgumentException('The payment field must be an object.');
        }

        return new self(
            channelId: (int) $data['channel_id'],
            expectedChannelConfigHash: strtolower(trim((string) $data['expected_channel_config_hash'])),
            expectedGrandTotal: trim((string) $data['expected_grand_total']),
            items: $items,
            payment: CheckoutPaymentData::fromArray($data['payment']),
            customerNote: isset($data['customer_note']) ? trim((string) $data['customer_note']) : null,
        );
    }
}
