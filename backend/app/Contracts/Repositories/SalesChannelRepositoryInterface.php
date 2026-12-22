<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface SalesChannelRepositoryInterface
{
    /**
     * Paginate channels with the current outlet's configuration eager loaded.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage, int $outletId): LengthAwarePaginator;

    /**
     * Whole filtered list for dropdowns, with the current outlet's
     * configuration eager loaded.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, SalesChannel>
     */
    public function all(array $filters, int $outletId): Collection;

    /**
     * Find one channel with only the current outlet's configuration loaded.
     */
    public function findByIdForOutlet(int $id, int $outletId): ?SalesChannel;

    /**
     * Lock one channel row for a write transaction.
     */
    public function lockById(int $id): ?SalesChannel;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): SalesChannel;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SalesChannel $channel, array $data): bool;

    public function delete(SalesChannel $channel): ?bool;

    /**
     * Whether any variant or modifier channel price references the channel.
     */
    public function hasPriceRows(int $channelId): bool;

    /**
     * Whether any bulk pricing log targets the channel.
     */
    public function hasBulkLogs(int $channelId): bool;
}
