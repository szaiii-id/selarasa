<?php

use App\Services\SalesChannel\ChannelBulkPricingCalculator;

beforeEach(function () {
    $this->calculator = new ChannelBulkPricingCalculator;
});

describe('ChannelBulkPricingCalculator', function () {

    it('applies a percentage markup', function () {
        expect($this->calculator->apply('10000.00', 'percent', '25.00'))
            ->toBe('12500.00');
    });

    it('applies a nominal markup', function () {
        expect($this->calculator->apply('10000.00', 'nominal', '2500.00'))
            ->toBe('12500.00');
    });

    it('rounds to the Rupiah step', function (string $mode, string $expected) {
        expect($this->calculator->apply('12501.00', 'nominal', '0.00', '500', $mode))
            ->toBe($expected);
    })->with([
        'up' => ['up', '13000.00'],
        'down' => ['down', '12500.00'],
        'nearest' => ['nearest', '12500.00'],
    ]);

    it('rounds a half step away from zero for nearest', function () {
        expect($this->calculator->apply('12750.00', 'nominal', '0.00', '500', 'nearest'))
            ->toBe('13000.00');
    });

    it('keeps an exact multiple untouched', function () {
        expect($this->calculator->apply('12500.00', 'nominal', '0.00', '500', 'nearest'))
            ->toBe('12500.00');
    });

    it('rounds to two decimals when the step is zero', function () {
        expect($this->calculator->apply('9999.99', 'percent', '33.33'))
            ->toBe('13332.99');
    });

    it('rejects invalid inputs', function (string $price, string $type, string $value, string $step, string $mode) {
        expect(fn () => $this->calculator->apply($price, $type, $value, $step, $mode))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        'negative source' => ['-1.00', 'percent', '0.00', '0', 'nearest'],
        'malformed source' => ['abc', 'percent', '0.00', '0', 'nearest'],
        'unknown markup type' => ['10000.00', 'multiplier', '2.00', '0', 'nearest'],
        'malformed markup' => ['10000.00', 'percent', '1e3', '0', 'nearest'],
        'unknown rounding mode' => ['10000.00', 'percent', '10.00', '500', 'sideways'],
        'malformed step' => ['10000.00', 'percent', '10.00', '5.5', 'nearest'],
    ]);

    it('rejects a price beyond the column limit', function () {
        expect(fn () => $this->calculator->apply('9999999999999999.99', 'nominal', '1.00'))
            ->toThrow(InvalidArgumentException::class);
    });
});
