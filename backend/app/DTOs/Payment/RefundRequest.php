<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\Models\PaymentRefund;

/**
 * Request to issue (or retry with the same refund_key) a gateway refund.
 */
final readonly class RefundRequest
{
    public function __construct(
        public string $merchantOrderId,
        public string $refundKey,
        public string $amount,
        public string $reason,
        public string $credentialProfileKey,
        public string $refundType = PaymentRefund::TYPE_FULL,
        public ?string $acquirer = null,
    ) {}
}
