<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\DTOs\Order\CheckoutOrderItemData;
use App\Models\PaymentIntent;

/**
 * Validated POS create-payment-intent payload.
 */
final readonly class CreatePaymentIntentData
{
    /**
     * @param  list<CheckoutOrderItemData>  $items
     */
    public function __construct(
        public string $sourceType,
        public ?int $openBillId = null,
        public ?int $expectedBillVersion = null,
        public ?int $salesChannelId = null,
        public ?string $expectedGrandTotal = null,
        public array $items = [],
        public ?string $customerNote = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $sourceType = trim((string) ($data['source_type'] ?? ''));
        $items = [];

        if ($sourceType === PaymentIntent::SOURCE_DIRECT_CHECKOUT) {
            foreach ((array) ($data['items'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = CheckoutOrderItemData::fromArray($item);
                }
            }
        }

        return new self(
            sourceType: $sourceType,
            openBillId: isset($data['open_bill_id']) ? (int) $data['open_bill_id'] : null,
            expectedBillVersion: isset($data['expected_bill_version']) ? (int) $data['expected_bill_version'] : null,
            salesChannelId: isset($data['sales_channel_id']) ? (int) $data['sales_channel_id'] : null,
            expectedGrandTotal: isset($data['expected_grand_total']) ? trim((string) $data['expected_grand_total']) : null,
            items: $items,
            customerNote: isset($data['customer_note']) ? trim((string) $data['customer_note']) : null,
        );
    }
}
