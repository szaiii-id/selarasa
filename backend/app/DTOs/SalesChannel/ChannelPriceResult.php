<?php

declare(strict_types=1);

namespace App\DTOs\SalesChannel;

use App\Support\BcMath;
use InvalidArgumentException;

/**
 * Outcome of resolving one catalog item on one sales channel.
 *
 * `price` is only set when the status is available: an unavailable item, an
 * unassigned outlet row or a missing channel price row never exposes a price,
 * so callers cannot sell an item the channel has no explicit price for.
 */
final readonly class ChannelPriceResult
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_CHANNEL_PRICE_MISSING = 'channel_price_missing';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_OUTLET_NOT_ASSIGNED = 'outlet_not_assigned';

    private function __construct(
        public string $status,
        public ?string $price,
        public ?string $unavailableReason,
    ) {}

    /**
     * @throws InvalidArgumentException when the price is not a non-negative decimal with at most two decimals
     */
    public static function available(string $price): self
    {
        $price = trim($price);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $price) !== 1) {
            throw new InvalidArgumentException(
                "Invalid channel price [{$price}]: expected a non-negative decimal with at most two decimals."
            );
        }

        return new self(
            self::STATUS_AVAILABLE,
            BcMath::round($price, BcMath::MONEY_SCALE),
            null,
        );
    }

    public static function channelPriceMissing(): self
    {
        return new self(self::STATUS_CHANNEL_PRICE_MISSING, null, null);
    }

    public static function unavailable(?string $reason): self
    {
        return new self(self::STATUS_UNAVAILABLE, null, $reason);
    }

    /**
     * The item has no row for this outlet at all, so there is nothing to sell
     * regardless of the channel.
     */
    public static function outletNotAssigned(): self
    {
        return new self(self::STATUS_OUTLET_NOT_ASSIGNED, null, null);
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE;
    }
}
