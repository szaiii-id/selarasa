<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletSalesChannelRepositoryInterface;
use App\Models\OutletSalesChannel;

class OutletSalesChannelRepository implements OutletSalesChannelRepositoryInterface
{
    public function findForOutletChannel(int $outletId, int $channelId): ?OutletSalesChannel
    {
        return OutletSalesChannel::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channelId)
            ->first();
    }

    public function lockForOutletChannel(int $outletId, int $channelId): ?OutletSalesChannel
    {
        return OutletSalesChannel::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channelId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): OutletSalesChannel
    {
        return OutletSalesChannel::query()->create($data)->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletSalesChannel $config, array $data): bool
    {
        return $config->update($data);
    }
}
