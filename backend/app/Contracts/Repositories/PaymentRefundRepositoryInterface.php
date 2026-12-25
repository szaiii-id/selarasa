<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\PaymentRefund;

interface PaymentRefundRepositoryInterface
{
    public function findByProviderAndRefundKey(string $provider, string $refundKey): ?PaymentRefund;

    public function findByProviderAndProviderRefundId(string $provider, string $providerRefundId): ?PaymentRefund;
}
