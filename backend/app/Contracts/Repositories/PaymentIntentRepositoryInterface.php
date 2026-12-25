<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\PaymentIntent;

interface PaymentIntentRepositoryInterface
{
    public function findByProviderAndMerchantOrderId(string $provider, string $merchantOrderId): ?PaymentIntent;
}
