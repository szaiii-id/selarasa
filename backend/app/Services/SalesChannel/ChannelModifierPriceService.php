<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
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
 * Matrix and single edits of a modifier option's price on one sales channel.
 *
 * Same contract as ChannelVariantPriceService: the matrix is built from the
 * outlet's assigned options (missing rows stay visible), channel rows are
 * batch loaded, and writes are optimistic-locked through `version` with a
 * created row starting at version 1.
 */
final class ChannelModifierPriceService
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

        /** @var Collection<int, OutletModifierOption> $rows */
        $rows = $paginator->getCollection();
        $this->attachChannelRows($channel, $rows);

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, OutletModifierOption>
     */
    public function all(SalesChannel $channel, array $filters): Collection
    {
        $rows = $this->matrixQuery($channel, $filters)->get();
        $this->attachChannelRows($channel, $rows);

        return $rows;
    }

    public function updatePrice(
        SalesChannel $channel,
        int $optionId,
        string $priceDelta,
        int $expectedVersion,
        User $user,
    ): OutletModifierChannelPrice {
        return DB::transaction(function () use ($channel, $optionId, $priceDelta, $expectedVersion, $user): OutletModifierChannelPrice {
            $this->lockChannel($channel);
            $outletRow = $this->outletRow($optionId);
            $row = $this->lockRow($channel, $optionId);

            if ($row === null) {
                if ($expectedVersion !== 0) {
                    throw $this->missingRowConflict();
                }

                try {
                    return OutletModifierChannelPrice::query()->create([
                        'outlet_id' => $this->outletContext->id(),
                        'modifier_option_id' => $optionId,
                        'sales_channel_id' => $channel->id,
                        'price_delta' => $priceDelta,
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
            $row->update(['price_delta' => $priceDelta, 'updated_by' => $user->id]);
            $row->increment('version');

            return $row->refresh();
        });
    }

    public function updateAvailability(
        SalesChannel $channel,
        int $optionId,
        bool $available,
        ?string $reason,
        int $expectedVersion,
        User $user,
    ): OutletModifierChannelPrice {
        return DB::transaction(function () use ($channel, $optionId, $available, $reason, $expectedVersion, $user): OutletModifierChannelPrice {
            $this->lockChannel($channel);
            $this->outletRow($optionId);

            $row = $this->lockRow($channel, $optionId)
                ?? throw new ModelNotFoundException('The modifier option has no price on this channel yet.');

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
     * the price read and its insert.
     */
    private function lockChannel(SalesChannel $channel): void
    {
        SalesChannel::query()->whereKey($channel->id)->lockForUpdate()->first()
            ?? throw new ModelNotFoundException("Sales channel with ID {$channel->id} not found.");
    }

    private function outletRow(int $optionId): OutletModifierOption
    {
        return OutletModifierOption::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('modifier_option_id', $optionId)
            ->whereHas('modifierOption')
            ->first()
            ?? throw new ModelNotFoundException('The modifier option is not assigned to this outlet.');
    }

    private function lockRow(SalesChannel $channel, int $optionId): ?OutletModifierChannelPrice
    {
        return OutletModifierChannelPrice::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('sales_channel_id', $channel->id)
            ->where('modifier_option_id', $optionId)
            ->lockForUpdate()
            ->first();
    }

    private function assertVersion(OutletModifierChannelPrice $row, int $expectedVersion): void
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
     * @return Builder<OutletModifierOption>
     */
    private function matrixQuery(SalesChannel $channel, array $filters): Builder
    {
        $outletId = $this->outletContext->id();

        return OutletModifierOption::query()
            ->where('outlet_id', $outletId)
            // An outlet row outlives a soft-deleted option; hide it rather
            // than dereferencing a null relation in the resource.
            ->whereHas('modifierOption')
            ->with(['modifierOption.modifierGroup'])
            ->when(
                isset($filters['modifier_group_id']),
                fn (Builder $query) => $query->whereHas(
                    'modifierOption',
                    fn (Builder $option) => $option->where('modifier_group_id', $filters['modifier_group_id'])
                )
            )
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->whereHas('modifierOption', function (Builder $option) use ($filters): void {
                    $option->where('name', 'ilike', '%'.$filters['search'].'%')
                        ->orWhereHas(
                            'modifierGroup',
                            fn (Builder $group) => $group->where('name', 'ilike', '%'.$filters['search'].'%')
                        );
                })
            )
            ->when(
                isset($filters['availability']) && $filters['availability'] !== '',
                fn (Builder $query) => $this->filterAvailability($query, $channel, $filters['availability'])
            )
            ->orderBy('modifier_option_id');
    }

    private function filterAvailability(Builder $query, SalesChannel $channel, string $availability): void
    {
        $outletId = $this->outletContext->id();

        $channelRow = fn ($sub) => $sub
            ->selectRaw('1')
            ->from('outlet_modifier_channel_prices')
            ->whereColumn('outlet_modifier_channel_prices.modifier_option_id', 'outlet_modifier_options.modifier_option_id')
            ->where('outlet_modifier_channel_prices.outlet_id', $outletId)
            ->where('outlet_modifier_channel_prices.sales_channel_id', $channel->id);

        match ($availability) {
            'available' => $query
                ->where('outlet_modifier_options.is_available', true)
                ->whereExists(fn ($sub) => $channelRow($sub)->where('outlet_modifier_channel_prices.is_available_on_channel', true)),
            'unavailable' => $query->where(fn (Builder $inner) => $inner
                ->where('outlet_modifier_options.is_available', false)
                ->orWhereExists(fn ($sub) => $channelRow($sub)->where('outlet_modifier_channel_prices.is_available_on_channel', false))),
            // Mirrors the status precedence: an unavailable outlet item is
            // reported as unavailable, never as a missing channel price.
            default => $query
                ->where('outlet_modifier_options.is_available', true)
                ->whereNotExists(fn ($sub) => $channelRow($sub)),
        };
    }

    /**
     * @param  Collection<int, OutletModifierOption>  $rows
     */
    private function attachChannelRows(SalesChannel $channel, Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $channelRows = OutletModifierChannelPrice::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('sales_channel_id', $channel->id)
            ->whereIn('modifier_option_id', $rows->pluck('modifier_option_id')->all())
            ->get()
            ->keyBy('modifier_option_id');

        foreach ($rows as $row) {
            $channelRow = $channelRows->get((int) $row->modifier_option_id);

            $row->setRelation('channelPriceRow', $channelRow);
            $row->setRelation(
                'priceResolution',
                $this->pricing->modifierPriceFromRows($row->modifierOption, $channel, $row, $channelRow),
            );
        }
    }
}
