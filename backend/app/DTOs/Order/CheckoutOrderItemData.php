<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use InvalidArgumentException;

/**
 * One requested order line before server-side validation and pricing.
 */
final readonly class CheckoutOrderItemData
{
    /**
     * @param  list<int>  $selectedOptionIds
     * @param  array<int, string>|null  $expectedModifierPriceDeltas  option id => money string
     */
    public function __construct(
        public int $variantId,
        public int $quantity,
        public array $selectedOptionIds = [],
        public ?string $expectedUnitPrice = null,
        public ?array $expectedModifierPriceDeltas = null,
        public ?string $notes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! array_key_exists('variant_id', $data) || ! array_key_exists('quantity', $data)) {
            throw new InvalidArgumentException('Each order item requires variant_id and quantity.');
        }

        $optionIds = [];

        foreach ((array) ($data['selected_option_ids'] ?? []) as $optionId) {
            $optionIds[] = (int) $optionId;
        }

        $optionIds = array_values(array_unique($optionIds));
        sort($optionIds, SORT_NUMERIC);

        $expectedDeltas = $data['expected_modifier_price_deltas'] ?? null;

        return new self(
            variantId: (int) $data['variant_id'],
            quantity: (int) $data['quantity'],
            selectedOptionIds: $optionIds,
            expectedUnitPrice: isset($data['expected_unit_price']) ? (string) $data['expected_unit_price'] : null,
            expectedModifierPriceDeltas: is_array($expectedDeltas) ? self::normalizeExpectedDeltas($expectedDeltas) : null,
            notes: isset($data['notes']) ? trim((string) $data['notes']) : null,
        );
    }

    /**
     * Accept either an option_id => delta map or a list of
     * { modifier_option_id, price_delta } pairs.
     *
     * @param  array<mixed>  $deltas
     * @return array<int, string>
     */
    private static function normalizeExpectedDeltas(array $deltas): array
    {
        $normalized = [];

        foreach ($deltas as $key => $value) {
            if (is_array($value)) {
                $optionId = $value['modifier_option_id'] ?? $value['option_id'] ?? null;
                $delta = $value['price_delta'] ?? $value['delta'] ?? null;
            } else {
                $optionId = $key;
                $delta = $value;
            }

            if ($optionId === null || $delta === null) {
                continue;
            }

            $normalized[(string) (int) $optionId] = trim((string) $delta);
        }

        ksort($normalized, SORT_NATURAL);

        return $normalized;
    }
}
