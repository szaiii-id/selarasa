<?php

use App\DTOs\SalesChannel\ChannelPriceResult;

describe('ChannelPriceResult', function () {

    it('normalizes an available price to two decimals', function (string $input, string $expected) {
        $result = ChannelPriceResult::available($input);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_AVAILABLE)
            ->and($result->price)->toBe($expected)
            ->and($result->unavailableReason)->toBeNull()
            ->and($result->isAvailable())->toBeTrue();
    })->with([
        ['10000', '10000.00'],
        ['10000.5', '10000.50'],
        ['0', '0.00'],
    ]);

    it('rejects a malformed or over-precise price', function (string $price) {
        expect(fn () => ChannelPriceResult::available($price))
            ->toThrow(InvalidArgumentException::class);
    })->with(['', 'abc', '-5', '1e3', '0.005', '10.999', '12,50']);

    it('never exposes a price when the channel price is missing', function () {
        $result = ChannelPriceResult::channelPriceMissing();

        expect($result->status)->toBe(ChannelPriceResult::STATUS_CHANNEL_PRICE_MISSING)
            ->and($result->price)->toBeNull()
            ->and($result->unavailableReason)->toBeNull()
            ->and($result->isAvailable())->toBeFalse();
    });

    it('keeps the unavailability reason and hides the price', function () {
        $result = ChannelPriceResult::unavailable('Sold out');

        expect($result->status)->toBe(ChannelPriceResult::STATUS_UNAVAILABLE)
            ->and($result->price)->toBeNull()
            ->and($result->unavailableReason)->toBe('Sold out')
            ->and($result->isAvailable())->toBeFalse();
    });
});
