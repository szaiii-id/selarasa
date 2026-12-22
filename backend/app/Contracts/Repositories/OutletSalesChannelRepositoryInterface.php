<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\OutletSalesChannel;

interface OutletSalesChannelRepositoryInterface
{
    /**
     * The current outlet's configuration of one channel.
     */
    public function findForOutletChannel(int $outletId, int $channelId): ?OutletSalesChannel;

    /**
     * Lock the current outlet's configuration row for a write transaction.
     */
    public function lockForOutletChannel(int $outletId, int $channelId): ?OutletSalesChannel;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): OutletSalesChannel;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletSalesChannel $config, array $data): bool;
}
