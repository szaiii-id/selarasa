<?php

use App\Services\WacCalculationService;

beforeEach(function () {
    $this->service = new WacCalculationService;
});

describe('moving WAC', function () {

    it('adds the purchase cost to the value and recalculates WAC when stock exists', function () {
        $result = $this->service->calculate(
            stockQty: '100',
            inventoryValue: '1000000',
            wac: '10000',
            qtyDelta: '50',
            costDelta: '600000'
        );

        expect($result->stockQty)->toBe('150.0000')
            ->and($result->inventoryValue)->toBe('1600000.0000')
            ->and($result->wacUnitCost)->toBe('10666.6667');
    });

    it('derives WAC from the purchase when the old stock is zero', function () {
        $result = $this->service->calculate(
            stockQty: '0',
            inventoryValue: '0',
            wac: '0',
            qtyDelta: '10',
            costDelta: '150000'
        );

        expect($result->stockQty)->toBe('10.0000')
            ->and($result->inventoryValue)->toBe('150000.0000')
            ->and($result->wacUnitCost)->toBe('15000.0000');
    });

    it('derives WAC from the purchase when the old stock is negative', function () {
        $result = $this->service->calculate(
            stockQty: '-5',
            inventoryValue: '0',
            wac: '0',
            qtyDelta: '10',
            costDelta: '100000'
        );

        expect($result->stockQty)->toBe('5.0000')
            ->and($result->inventoryValue)->toBe('50000.0000')
            ->and($result->wacUnitCost)->toBe('10000.0000');
    });

    it('keeps WAC on outgoing stock and reduces the value at that WAC', function () {
        $result = $this->service->calculate(
            stockQty: '150',
            inventoryValue: '1600000',
            wac: '10666.6667',
            qtyDelta: '-20',
            costDelta: '0'
        );

        expect($result->stockQty)->toBe('130.0000')
            ->and($result->wacUnitCost)->toBe('10666.6667')
            ->and($result->inventoryValue)->toBe('1386666.6660');
    });

    it('absorbs rounding drift by forcing value to zero when stock drains to zero', function () {
        $result = $this->service->calculate(
            stockQty: '10',
            inventoryValue: '100000.0001',
            wac: '10000.0000',
            qtyDelta: '-10',
            costDelta: '0'
        );

        expect($result->stockQty)->toBe('0.0000')
            ->and($result->inventoryValue)->toBe('0.0000')
            ->and($result->wacUnitCost)->toBe('10000.0000');
    });

    it('keeps the value untouched for bonus stock (zero cost) and dilutes WAC', function () {
        $result = $this->service->calculate(
            stockQty: '10',
            inventoryValue: '100000',
            wac: '10000',
            qtyDelta: '5',
            costDelta: '0'
        );

        expect($result->stockQty)->toBe('15.0000')
            ->and($result->inventoryValue)->toBe('100000.0000')
            ->and($result->wacUnitCost)->toBe('6666.6667');
    });

    it('uses the net cost after discount and shipping for the WAC', function () {
        $result = $this->service->calculate(
            stockQty: '0',
            inventoryValue: '0',
            wac: '0',
            qtyDelta: '100',
            costDelta: '970000'
        );

        expect($result->stockQty)->toBe('100.0000')
            ->and($result->inventoryValue)->toBe('970000.0000')
            ->and($result->wacUnitCost)->toBe('9700.0000');
    });

    it('keeps WAC on a positive adjustment and values the delta at WAC', function () {
        $result = $this->service->calculate(
            stockQty: '10',
            inventoryValue: '100000',
            wac: '10000',
            qtyDelta: '5',
            costDelta: '0',
            kind: 'adjust'
        );

        expect($result->stockQty)->toBe('15.0000')
            ->and($result->inventoryValue)->toBe('150000.0000')
            ->and($result->wacUnitCost)->toBe('10000.0000');
    });

    it('treats a negative adjustment like outgoing stock', function () {
        $result = $this->service->calculate(
            stockQty: '15',
            inventoryValue: '150000',
            wac: '10000',
            qtyDelta: '-5',
            costDelta: '0',
            kind: 'adjust'
        );

        expect($result->stockQty)->toBe('10.0000')
            ->and($result->inventoryValue)->toBe('100000.0000')
            ->and($result->wacUnitCost)->toBe('10000.0000');
    });

    it('rejects a quantity delta that rounds to zero at four decimals', function () {
        $this->service->calculate(
            stockQty: '10',
            inventoryValue: '100000',
            wac: '10000',
            qtyDelta: '0.00004',
            costDelta: '0'
        );
    })->throws(InvalidArgumentException::class);

    it('rounds WAC half up to four decimals without float drift', function () {
        $result = $this->service->calculate(
            stockQty: '3',
            inventoryValue: '10',
            wac: '3.3333',
            qtyDelta: '2',
            costDelta: '10'
        );

        expect($result->stockQty)->toBe('5.0000')
            ->and($result->inventoryValue)->toBe('20.0000')
            ->and($result->wacUnitCost)->toBe('4.0000');
    });

    it('keeps full precision for large values', function () {
        $result = $this->service->calculate(
            stockQty: '1000000',
            inventoryValue: '123456789.1234',
            wac: '123.4568',
            qtyDelta: '0.0001',
            costDelta: '0.01'
        );

        expect($result->stockQty)->toBe('1000000.0001')
            ->and($result->inventoryValue)->toBe('123456789.1334')
            ->and($result->wacUnitCost)->toBe('123.4568');
    });
});
