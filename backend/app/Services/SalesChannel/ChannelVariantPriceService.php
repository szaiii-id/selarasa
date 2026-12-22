<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Matrix and single edits of a variant's price on one sales channel.
 *
 * The matrix is built from the outlet's assigned variants, so an item without
 * a channel price row still appears (status channel_price_missing) instead of
 * disappearing. Channel rows are batch loaded for the page to avoid N+1.
 *
 * Writes are optimistic-locked through `version`: a created row starts at
 * version 1, so the version 0 a client sends after reading a missing row can
 * never overwrite a row another client just created.
 */
final class ChannelVariantPriceService
{
    public function __construct(
        private readonly OutletContext $outletContext,
        private readonly ChannelPricingService $pricing,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(SalesChannel $channel, array $filters, int $perPage): LengthAwarePaginator
    {
        $paginator = $this->matrixQuery($channel, $filters)->paginate(max(1, $perPage));

        /** @var Collection<int, OutletProductVariant> $rows */
        $rows = $paginator->getCollection();
        $this->attachChannelRows($channel, $rows);

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, OutletProductVariant>
     */
    public function all(SalesChannel $channel, array $filters): Collection
    {
        $rows = $this->matrixQuery($channel, $filters)->get();
        $this->attachChannelRows($channel, $rows);

        return $rows;
    }

    public function updatePrice(
        SalesChannel $channel,
        int $variantId,
        string $price,
        int $expectedVersion,
        User $user,
    ): OutletVariantChannelPrice {
        return DB::transaction(function () use ($channel, $variantId, $price, $expectedVersion, $user): OutletVariantChannelPrice {
            $this->lockChannel($channel);
            $outletRow = $this->outletRow($variantId);
            $row = $this->lockRow($channel, $variantId);

            if ($row === null) {
                if ($expectedVersion !== 0) {
                    throw $this->missingRowConflict();
                }

                try {
                    return OutletVariantChannelPrice::query()->create([
                        'outlet_id' => $this->outletContext->id(),
                        'product_variant_id' => $variantId,
                        'sales_channel_id' => $channel->id,
                        'price' => $price,
                        'is_available_on_channel' => $outletRow->is_available,
                        'unavailable_reason' => $outletRow->is_available ? null : $outletRow->unavailable_reason,
                        'version' => 1,
                        'updated_by' => $user->id,
                    ]);
                } catch (QueryException $exception) {
                    throw $this->mapUniqueViolation($exception);
                }
            }

            $this->assertVersion($row, $expectedVersion);
            $row->update(['price' => $price, 'updated_by' => $user->id]);
            $row->increment('version');

            return $row->refresh();
        });
    }

    public function updateAvailability(
        SalesChannel $channel,
        int $variantId,
        bool $available,
        ?string $reason,
        int $expectedVersion,
        User $user,
    ): OutletVariantChannelPrice {
        return DB::transaction(function () use ($channel, $variantId, $available, $reason, $expectedVersion, $user): OutletVariantChannelPrice {
            $this->lockChannel($channel);
            $this->outletRow($variantId);

            $row = $this->lockRow($channel, $variantId)
                ?? throw new ModelNotFoundException('The variant has no price on this channel yet.');

            $this->assertVersion($row, $expectedVersion);
            $row->update([
                'is_available_on_channel' => $available,
                'unavailable_reason' => $available ? null : $reason,
                'updated_by' => $user->id,
            ]);
            $row->increment('version');

            return $row->refresh();
        });
    }

    /**
     * Lock the channel row first (total lock order: channel, then price
     * rows) so a concurrent soft delete cannot retire the channel between
     * the price read and its insert. The soft-delete scope makes a channel
     * deleted while we waited resolve as missing.
     */
    private function lockChannel(SalesChannel $channel): void
    {
        SalesChannel::query()->whereKey($channel->id)->lockForUpdate()->first()
            ?? throw new ModelNotFoundException("Sales channel with ID {$channel->id} not found.");
    }

    private function outletRow(int $variantId): OutletProductVariant
    {
        return OutletProductVariant::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('product_variant_id', $variantId)
            ->whereHas('productVariant')
            ->first()
            ?? throw new ModelNotFoundException('The variant is not assigned to this outlet.');
    }

    private function lockRow(SalesChannel $channel, int $variantId): ?OutletVariantChannelPrice
    {
        return OutletVariantChannelPrice::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('sales_channel_id', $channel->id)
            ->where('product_variant_id', $variantId)
            ->lockForUpdate()
            ->first();
    }

    private function assertVersion(OutletVariantChannelPrice $row, int $expectedVersion): void
    {
        if ((int) $row->version !== $expectedVersion) {
            throw new ConflictHttpException(
                'The channel price was changed by someone else. Reload the latest version and try again.'
            );
        }
    }

    private function missingRowConflict(): ConflictHttpException
    {
        return new ConflictHttpException(
            'The channel price does not exist yet. Send version 0 to create it.'
        );
    }

    private function mapUniqueViolation(QueryException $exception): \Throwable
    {
        if ((string) ($exception->errorInfo[0] ?? '') === '23505') {
            return new ConflictHttpException(
                'The channel price was created concurrently. Reload and try again.'
            );
        }

        return $exception;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<OutletProductVariant>
     */
    private function matrixQuery(SalesChannel $channel, array $filters): Builder
    {
        $outletId = $this->outletContext->id();

        return OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            // An outlet row outlives a soft-deleted variant; hide it rather
            // than dereferencing a null relation in the resource.
            ->whereHas('productVariant')
            ->with(['productVariant.product'])
            ->when(
                isset($filters['product_id']),
                fn (Builder $query) => $query->whereHas(
                    'productVariant',
                    fn (Builder $variant) => $variant->where('product_id', $filters['product_id'])
                )
            )
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->whereHas('productVariant', function (Builder $variant) use ($filters): void {
                    $variant->where('name', 'ilike', '%'.$filters['search'].'%')
                        ->orWhere('sku', 'ilike', '%'.$filters['search'].'%')
                        ->orWhereHas(
                            'product',
                            fn (Builder $product) => $product->where('name', 'ilike', '%'.$filters['search'].'%')
                        );
                })
            )
            ->when(
                isset($filters['availability']) && $filters['availability'] !== '',
                fn (Builder $query) => $this->filterAvailability($query, $channel, $filters['availability'])
            )
            ->orderBy('product_variant_id');
    }

    private function filterAvailability(Builder $query, SalesChannel $channel, string $availability): void
    {
        $outletId = $this->outletContext->id();

        $channelRow = fn ($sub) => $sub
            ->selectRaw('1')
            ->from('outlet_variant_channel_prices')
            ->whereColumn('outlet_variant_channel_prices.product_variant_id', 'outlet_product_variants.product_variant_id')
            ->where('outlet_variant_channel_prices.outlet_id', $outletId)
            ->where('outlet_variant_channel_prices.sales_channel_id', $channel->id);

        match ($availability) {
            'available' => $query
                ->where('outlet_product_variants.is_available', true)
                ->whereExists(fn ($sub) => $channelRow($sub)->where('outlet_variant_channel_prices.is_available_on_channel', true)),
            'unavailable' => $query->where(fn (Builder $inner) => $inner
                ->where('outlet_product_variants.is_available', false)
                ->orWhereExists(fn ($sub) => $channelRow($sub)->where('outlet_variant_channel_prices.is_available_on_channel', false))),
            // Mirrors the status precedence: an unavailable outlet item is
            // reported as unavailable, never as a missing channel price.
            default => $query
                ->where('outlet_product_variants.is_available', true)
                ->whereNotExists(fn ($sub) => $channelRow($sub)),
        };
    }

    /**
     * @param  Collection<int, OutletProductVariant>  $rows
     */
    private function attachChannelRows(SalesChannel $channel, Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $channelRows = OutletVariantChannelPrice::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('sales_channel_id', $channel->id)
            ->whereIn('product_variant_id', $rows->pluck('product_variant_id')->all())
            ->get()
            ->keyBy('product_variant_id');

        foreach ($rows as $row) {
            $channelRow = $channelRows->get((int) $row->product_variant_id);

            $row->setRelation('channelPriceRow', $channelRow);
            $row->setRelation(
                'priceResolution',
                $this->pricing->variantPriceFromRows($row->productVariant, $channel, $row, $channelRow),
            );
        }
    }
}
