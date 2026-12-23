<?php

use App\Services\Payment\CashRoundingCalculator;

describe('CashRoundingCalculator', function () {

    it('rounds the documented matrix', function (string $amount, string $mode, string $rounded, string $rounding) {
        $result = (new CashRoundingCalculator)->calculate($amount, $mode);

        expect($result->roundedAmount)->toBe($rounded)
            ->and($result->roundingAmount)->toBe($rounding);
    })->with([
        ['amount' => '100440.00', 'mode' => 'nearest_100', 'rounded' => '100400.00', 'rounding' => '-40.00'],
        ['amount' => '100450.00', 'mode' => 'nearest_100', 'rounded' => '100500.00', 'rounding' => '50.00'],
        ['amount' => '100250.00', 'mode' => 'nearest_500', 'rounded' => '100500.00', 'rounding' => '250.00'],
        ['amount' => '100249.00', 'mode' => 'nearest_500', 'rounded' => '100000.00', 'rounding' => '-249.00'],
        ['amount' => '100485.00', 'mode' => 'down_100', 'rounded' => '100400.00', 'rounding' => '-85.00'],
        ['amount' => '100485.00', 'mode' => 'down_500', 'rounded' => '100000.00', 'rounding' => '-485.00'],
        ['amount' => '485.00', 'mode' => 'down_500', 'rounded' => '485.00', 'rounding' => '0.00'],
        ['amount' => '100485.00', 'mode' => 'none', 'rounded' => '100485.00', 'rounding' => '0.00'],
        ['amount' => '100000.00', 'mode' => 'nearest_500', 'rounded' => '100000.00', 'rounding' => '0.00'],
        ['amount' => '0.00', 'mode' => 'nearest_100', 'rounded' => '0.00', 'rounding' => '0.00'],
    ]);

    it('never rounds a non-cash amount to zero', function () {
        $result = (new CashRoundingCalculator)->calculate('49.00', 'down_500');

        expect($result->roundedAmount)->toBe('49.00')
            ->and($result->roundingAmount)->toBe('0.00');
    });
});
