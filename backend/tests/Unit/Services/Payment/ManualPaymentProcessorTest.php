<?php

use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\PaymentLineData;
use App\Exceptions\PaymentConfigChangedException;
use App\Exceptions\PaymentValidationException;
use App\Models\OutletPaymentSetting;
use App\Models\SalesChannel;
use App\Services\Payment\CashRoundingCalculator;
use App\Services\Payment\ManualPaymentProcessor;

function paymentSettings(array $overrides = []): OutletPaymentSetting
{
    return new OutletPaymentSetting(array_merge([
        'cash_rounding_mode' => 'nearest_100',
        'enabled_payment_methods' => ['cash', 'qris', 'edc_debit', 'edc_credit', 'bank_transfer'],
        'require_reference_for_edc' => false,
        'require_reference_for_transfer' => false,
        'max_split_payments' => 4,
        'version' => 0,
    ], $overrides));
}

function paymentLine(array $overrides = []): PaymentLineData
{
    return new PaymentLineData(...array_merge([
        'paymentMethod' => 'cash',
        'amount' => '100500.00',
        'cashReceived' => '150000.00',
        'externalReference' => null,
        'referenceNumber' => null,
        'issuerLabel' => null,
        'cardLast4' => null,
    ], $overrides));
}

function paymentContext(array $lines, array $settings = [], ?string $expectedMode = null, string $grandTotal = '100485.00', string $channelType = SalesChannel::TYPE_DIRECT): PaymentContext
{
    return new PaymentContext(
        channelType: $channelType,
        grandTotal: $grandTotal,
        expectedRoundingMode: $expectedMode,
        settings: paymentSettings($settings),
        lines: $lines,
    );
}

function manualPaymentProcessor(): ManualPaymentProcessor
{
    return new ManualPaymentProcessor(new CashRoundingCalculator);
}

describe('ManualPaymentProcessor', function () {

    it('rounds a full cash payment and computes the change', function () {
        $result = manualPaymentProcessor()->process(paymentContext([paymentLine()]));

        expect($result->roundingAmount)->toBe('15.00')
            ->and($result->totalPaid)->toBe('100500.00')
            ->and($result->lines[0]->amount)->toBe('100500.00')
            ->and($result->lines[0]->cashReceived)->toBe('150000.00')
            ->and($result->lines[0]->changeAmount)->toBe('49500.00')
            ->and($result->lines[0]->provider)->toBe('manual')
            ->and($result->lines[0]->paymentStatus)->toBe('captured');
    });

    it('rounds only the cash remainder of a split payment', function () {
        $result = manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'qris', 'amount' => '50000.00', 'cashReceived' => null, 'referenceNumber' => 'QRIS-982104']),
            paymentLine(['amount' => '50500.00']),
        ]));

        expect($result->roundingAmount)->toBe('15.00')
            ->and($result->totalPaid)->toBe('100500.00')
            ->and(array_map(fn ($line) => $line->amount, $result->lines))->toBe(['50000.00', '50500.00']);
    });

    it('rejects an unrounded cash amount from the client', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['amount' => '50485.00', 'cashReceived' => '100000.00']),
        ]));
    })->throws(PaymentValidationException::class);

    it('rejects two cash lines', function () {
        manualPaymentProcessor()->process(paymentContext([paymentLine(), paymentLine()]));
    })->throws(PaymentValidationException::class);

    it('rejects non-cash at or above the bill when cash exists', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'qris', 'amount' => '100485.00', 'cashReceived' => null]),
            paymentLine(['amount' => '100500.00']),
        ]));
    })->throws(PaymentValidationException::class);

    it('accepts several non-cash lines that sum exactly to the bill', function () {
        $result = manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'qris', 'amount' => '50485.00', 'cashReceived' => null]),
            paymentLine(['paymentMethod' => 'qris', 'amount' => '50000.00', 'cashReceived' => null]),
        ]));

        expect($result->roundingAmount)->toBe('0.00')
            ->and($result->totalPaid)->toBe('100485.00')
            ->and($result->lines)->toHaveCount(2);
    });

    it('rejects a short non-cash total', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'qris', 'amount' => '50000.00', 'cashReceived' => null]),
        ]));
    })->throws(PaymentValidationException::class);

    it('rejects insufficient cash received', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['cashReceived' => '100000.00']),
        ]));
    })->throws(PaymentValidationException::class);

    it('rejects a disabled method', function () {
        manualPaymentProcessor()->process(paymentContext(
            [paymentLine(['paymentMethod' => 'qris', 'amount' => '100485.00', 'cashReceived' => null])],
            ['enabled_payment_methods' => ['cash']],
        ));
    })->throws(PaymentValidationException::class);

    it('requires a reference for EDC when configured', function () {
        manualPaymentProcessor()->process(paymentContext(
            [paymentLine(['paymentMethod' => 'edc_debit', 'amount' => '100485.00', 'cashReceived' => null])],
            ['require_reference_for_edc' => true],
        ));
    })->throws(PaymentValidationException::class);

    it('rejects an invalid card last4', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'edc_debit', 'amount' => '100485.00', 'cashReceived' => null, 'cardLast4' => '4111111111111111']),
        ]));
    })->throws(PaymentValidationException::class);

    it('rejects a rounding mode changed after the quote', function () {
        manualPaymentProcessor()->process(paymentContext([paymentLine()], expectedMode: 'nearest_500'));
    })->throws(PaymentConfigChangedException::class);

    it('accepts the matching expected rounding mode', function () {
        manualPaymentProcessor()->process(paymentContext([paymentLine()], expectedMode: 'nearest_100'));
    })->throwsNoExceptions();

    it('keeps the aggregator rail single-line and exact', function () {
        $result = manualPaymentProcessor()->process(paymentContext(
            [paymentLine(['paymentMethod' => 'external_aggregator', 'amount' => '100485.00', 'cashReceived' => null, 'externalReference' => 'GOFOOD-1'])],
            channelType: SalesChannel::TYPE_AGGREGATOR,
        ));

        expect($result->roundingAmount)->toBe('0.00')
            ->and($result->lines[0]->externalReference)->toBe('GOFOOD-1');
    });

    it('rejects split or direct methods on aggregator channels', function () {
        manualPaymentProcessor()->process(paymentContext([
            paymentLine(['paymentMethod' => 'cash']),
            paymentLine(['paymentMethod' => 'qris', 'amount' => '50000.00', 'cashReceived' => null]),
        ], channelType: SalesChannel::TYPE_AGGREGATOR));
    })->throws(PaymentValidationException::class);
});
