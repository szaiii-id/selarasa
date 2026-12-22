<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\SalesChannelRepositoryInterface;
use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class SalesChannelRepository implements SalesChannelRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage, int $outletId): LengthAwarePaginator
    {
        return $this->filtered($filters, $outletId)->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, SalesChannel>
     */
    public function all(array $filters, int $outletId): Collection
    {
        return $this->filtered($filters, $outletId)->get();
    }

    public function findByIdForOutlet(int $id, int $outletId): ?SalesChannel
    {
        return SalesChannel::query()
            ->with(['outletConfigs' => fn ($query) => $query->where('outlet_id', $outletId)])
            ->find($id);
    }

    public function lockById(int $id): ?SalesChannel
    {
        return SalesChannel::query()->whereKey($id)->lockForUpdate()->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): SalesChannel
    {
        return SalesChannel::query()->create($data)->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SalesChannel $channel, array $data): bool
    {
        return $channel->update($data);
    }

    public function delete(SalesChannel $channel): ?bool
    {
        return $channel->delete();
    }

    public function hasPriceRows(int $channelId): bool
    {
        return DB::table('outlet_variant_channel_prices')
            ->where('sales_channel_id', $channelId)
            ->exists()
            || DB::table('outlet_modifier_channel_prices')
                ->where('sales_channel_id', $channelId)
                ->exists();
    }

    public function hasBulkLogs(int $channelId): bool
    {
        return DB::table('channel_price_bulk_logs')
            ->where('target_sales_channel_id', $channelId)
            ->exists();
    }

    /**
     * Shared query for index and dropdown modes: stable display order and the
     * current outlet's configuration eager loaded to avoid N+1.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<SalesChannel>
     */
    private function filtered(array $filters, int $outletId): Builder
    {
        return SalesChannel::query()
            ->with(['outletConfigs' => fn ($query) => $query->where('outlet_id', $outletId)])
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->where('code', 'ilike', '%'.$filters['search'].'%')
                    ->orWhere('name', 'ilike', '%'.$filters['search'].'%'))
            )
            ->when(
                array_key_exists('is_active', $filters) && $filters['is_active'] !== null,
                fn (Builder $query) => $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN))
            )
            ->when(
                isset($filters['channel_type']) && $filters['channel_type'] !== '',
                fn (Builder $query) => $query->where('channel_type', $filters['channel_type'])
            )
            ->ordered();
    }
}
