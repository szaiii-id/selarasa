<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\Models\OutletPaymentSetting;

/**
 * Everything the payment processor needs to validate one checkout.
 */
final readonly class PaymentContext
{
    /**
     * @param  list<PaymentLineData>  $lines
     */
    public function __construct(
        public string $channelType,
        public string $grandTotal,
        public ?string $expectedRoundingMode,
        public OutletPaymentSetting $settings,
        public array $lines,
    ) {}
}
