<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\DTOs\SalesChannel\ChannelPriceResult;
use App\Models\ModifierOption;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Support\OutletContext;
use InvalidArgumentException;

/**
 * Resolves the explicit per-channel price of a catalog item for the active
 * outlet.
 *
 * The channel price row is the only price source: a missing row is reported
 * as channel_price_missing and never falls back to the outlet price or the
 * variant template. Availability is row-level only (outlet row AND channel
 * row); callers remain responsible for product, variant and channel active
 * state.
 *
 * Status precedence when rows disagree:
 * 1. no outlet row            -> outlet_not_assigned
 * 2. outlet row unavailable   -> unavailable (outlet reason)
 * 3. no channel price row     -> channel_price_missing
 * 4. channel row unavailable  -> unavailable (channel reason)
 * 5. otherwise                -> available with the channel price
 */
final class ChannelPricingService
{
    public function __construct(
        private readonly OutletContext $outletContext,
    ) {}

    public function variantPrice(ProductVariant $variant, SalesChannel $channel): ChannelPriceResult
    {
        $outletId = $this->outletContext->id();

        return $this->variantPriceFromRows(
            $variant,
            $channel,
            OutletProductVariant::query()
                ->where('outlet_id', $outletId)
                ->where('product_variant_id', $variant->id)
                ->first(),
            OutletVariantChannelPrice::query()
                ->where('outlet_id', $outletId)
                ->where('product_variant_id', $variant->id)
                ->where('sales_channel_id', $channel->id)
                ->first(),
        );
    }

    /**
     * Same resolution with rows already loaded: `null` is the final state
     * "row missing", never "fetch it", so batch callers avoid N+1 queries.
     */
    public function variantPriceFromRows(
        ProductVariant $variant,
        SalesChannel $channel,
        ?OutletProductVariant $outletRow,
        ?OutletVariantChannelPrice $channelRow,
    ): ChannelPriceResult {
        $this->assertVariantRows($variant, $channel, $outletRow, $channelRow);

        return $this->decide(
            $outletRow !== null,
            (bool) $outletRow?->is_available,
            $outletRow?->unavailable_reason,
            $channelRow !== null,
            (bool) $channelRow?->is_available_on_channel,
            $channelRow?->unavailable_reason,
            (string) $channelRow?->price,
        );
    }

    public function modifierPrice(ModifierOption $option, SalesChannel $channel): ChannelPriceResult
    {
        $outletId = $this->outletContext->id();

        return $this->modifierPriceFromRows(
            $option,
            $channel,
            OutletModifierOption::query()
                ->where('outlet_id', $outletId)
                ->where('modifier_option_id', $option->id)
                ->first(),
            OutletModifierChannelPrice::query()
                ->where('outlet_id', $outletId)
                ->where('modifier_option_id', $option->id)
                ->where('sales_channel_id', $channel->id)
                ->first(),
        );
    }

    /**
     * Same resolution with rows already loaded: `null` is the final state
     * "row missing", never "fetch it".
     */
    public function modifierPriceFromRows(
        ModifierOption $option,
        SalesChannel $channel,
        ?OutletModifierOption $outletRow,
        ?OutletModifierChannelPrice $channelRow,
    ): ChannelPriceResult {
        $this->assertModifierRows($option, $channel, $outletRow, $channelRow);

        return $this->decide(
            $outletRow !== null,
            (bool) $outletRow?->is_available,
            $outletRow?->unavailable_reason,
            $channelRow !== null,
            (bool) $channelRow?->is_available_on_channel,
            $channelRow?->unavailable_reason,
            (string) $channelRow?->price_delta,
        );
    }

    /**
     * Single source of truth for the status precedence documented above.
     */
    private function decide(
        bool $outletAssigned,
        bool $outletAvailable,
        ?string $outletReason,
        bool $channelPriced,
        bool $channelAvailable,
        ?string $channelReason,
        string $price,
    ): ChannelPriceResult {
        if (! $outletAssigned) {
            return ChannelPriceResult::outletNotAssigned();
        }

        if (! $outletAvailable) {
            return ChannelPriceResult::unavailable($outletReason);
        }

        if (! $channelPriced) {
            return ChannelPriceResult::channelPriceMissing();
        }

        if (! $channelAvailable) {
            return ChannelPriceResult::unavailable($channelReason);
        }

        return ChannelPriceResult::available($price);
    }

    private function assertVariantRows(
        ProductVariant $variant,
        SalesChannel $channel,
        ?OutletProductVariant $outletRow,
        ?OutletVariantChannelPrice $channelRow,
    ): void {
        $outletId = $this->outletContext->id();

        if ($outletRow !== null
            && ($outletRow->outlet_id !== $outletId || $outletRow->product_variant_id !== (int) $variant->id)) {
            throw new InvalidArgumentException(
                'The outlet variant row does not belong to the requested outlet and variant.'
            );
        }

        if ($channelRow !== null
            && ($channelRow->outlet_id !== $outletId
                || $channelRow->product_variant_id !== (int) $variant->id
                || $channelRow->sales_channel_id !== (int) $channel->id)) {
            throw new InvalidArgumentException(
                'The channel price row does not belong to the requested outlet, variant and channel.'
            );
        }
    }

    private function assertModifierRows(
        ModifierOption $option,
        SalesChannel $channel,
        ?OutletModifierOption $outletRow,
        ?OutletModifierChannelPrice $channelRow,
    ): void {
        $outletId = $this->outletContext->id();

        if ($outletRow !== null
            && ($outletRow->outlet_id !== $outletId || $outletRow->modifier_option_id !== (int) $option->id)) {
            throw new InvalidArgumentException(
                'The outlet modifier row does not belong to the requested outlet and option.'
            );
        }

        if ($channelRow !== null
            && ($channelRow->outlet_id !== $outletId
                || $channelRow->modifier_option_id !== (int) $option->id
                || $channelRow->sales_channel_id !== (int) $channel->id)) {
            throw new InvalidArgumentException(
                'The modifier channel price row does not belong to the requested outlet, option and channel.'
            );
        }
    }
}
