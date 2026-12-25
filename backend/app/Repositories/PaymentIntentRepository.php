<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\PaymentIntentRepositoryInterface;
use App\Models\PaymentIntent;

class PaymentIntentRepository implements PaymentIntentRepositoryInterface
{
    public function findByProviderAndMerchantOrderId(string $provider, string $merchantOrderId): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->where('provider', $provider)
            ->where('merchant_order_id', $merchantOrderId)
            ->first();
    }
}
