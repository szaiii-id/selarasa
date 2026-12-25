<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\PaymentRefundRepositoryInterface;
use App\Models\PaymentRefund;

class PaymentRefundRepository implements PaymentRefundRepositoryInterface
{
    public function findByProviderAndRefundKey(string $provider, string $refundKey): ?PaymentRefund
    {
        return PaymentRefund::query()
            ->with('paymentIntent')
            ->where('provider', $provider)
            ->where('refund_key', $refundKey)
            ->first();
    }

    public function findByProviderAndProviderRefundId(string $provider, string $providerRefundId): ?PaymentRefund
    {
        return PaymentRefund::query()
            ->with('paymentIntent')
            ->where('provider', $provider)
            ->where('provider_refund_id', $providerRefundId)
            ->first();
    }
}
