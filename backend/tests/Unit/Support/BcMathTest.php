<?php

use App\Support\BcMath;

describe('BcMath::normalize', function () {

    it('normalizes plain decimals', function (string $input, string $expected) {
        expect(BcMath::normalize($input))->toBe($expected);
    })->with([
        ['001.5000', '1.5'],
        ['-0.0000', '0'],
        ['+5', '5'],
        ['0.00005', '0.00005'],
        ['9999999999999999.99', '9999999999999999.99'],
    ]);

    it('expands scientific notation without losing precision', function (string $input, string $expected) {
        expect(BcMath::normalize($input))->toBe($expected);
    })->with([
        ['1e3', '1000'],
        ['1e6', '1000000'],
        ['2.5e3', '2500'],
        ['1e-5', '0.00001'],
        ['-2.5e-2', '-0.025'],
        ['1.234e2', '123.4'],
        // A (float) cast would round this to 10000000000000000.
        ['9999999999999999.99e0', '9999999999999999.99'],
    ]);

    it('leaves non-numeric input for bcmath to reject', function () {
        expect(BcMath::normalize('abc'))->toBe('abc');
    });
});
