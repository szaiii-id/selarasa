<?php

use App\Exceptions\OutletNotAvailableException;

describe('OutletNotAvailableException', function () {

    it('names the missing outlet id', function () {
        $exception = OutletNotAvailableException::missingId(42);

        expect($exception->getMessage())->toContain('[42]')
            ->and($exception->statusCode())->toBe(503);
    });

    it('names the configured outlet code', function () {
        $exception = OutletNotAvailableException::missing('OUTLET-99');

        expect($exception->getMessage())->toContain('[OUTLET-99]');
    });
});
