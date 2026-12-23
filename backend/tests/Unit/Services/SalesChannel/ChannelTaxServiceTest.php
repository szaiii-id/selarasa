<?php

use App\DTOs\SalesChannel\ChannelTaxLine;
use App\Models\OutletSalesChannel;
use App\Services\SalesChannel\ChannelTaxService;

beforeEach(function () {
    $this->service = new ChannelTaxService;

    $this->config = fn (array $attributes = []): OutletSalesChannel => new OutletSalesChannel(array_merge([
        'tax_rate_percent' => '0.00',
        'service_charge_rate_percent' => '0.00',
        'tax_inclusive' => false,
        'service_charge_taxable' => false,
    ], $attributes));

    $this->line = fn (string $amount, bool $taxable = true, bool $serviceChargeable = true): ChannelTaxLine => new ChannelTaxLine(
        $amount,
        $taxable,
        $serviceChargeable,
    );
});

describe('ChannelTaxService', function () {

    it('charges nothing when every rate is zero', function () {
        $result = $this->service->calculate([($this->line)('10000.00')], ($this->config)());

        expect($result->subtotal)->toBe('10000.00')
            ->and($result->serviceCharge)->toBe('0.00')
            ->and($result->itemTax)->toBe('0.00')
            ->and($result->serviceChargeTax)->toBe('0.00')
            ->and($result->tax)->toBe('0.00')
            ->and($result->total)->toBe('10000.00');
    });

    it('applies the service charge only to service-chargeable lines', function () {
        $result = $this->service->calculate(
            [($this->line)('10000.00'), ($this->line)('5000.00', serviceChargeable: false)],
            ($this->config)(['service_charge_rate_percent' => '10.00']),
        );

        expect($result->serviceCharge)->toBe('1000.00')
            ->and($result->total)->toBe('16000.00');
    });

    it('applies exclusive tax only to taxable lines', function () {
        $result = $this->service->calculate(
            [($this->line)('10000.00'), ($this->line)('5000.00', taxable: false)],
            ($this->config)(['tax_rate_percent' => '10.00']),
        );

        expect($result->taxableItemAmount)->toBe('10000.00')
            ->and($result->itemTax)->toBe('1000.00')
            ->and($result->tax)->toBe('1000.00')
            ->and($result->total)->toBe('16000.00');
    });

    it('taxes the service charge only when the channel marks it taxable', function () {
        $lines = [($this->line)('10000.00')];
        $attributes = ['tax_rate_percent' => '10.00', 'service_charge_rate_percent' => '10.00'];

        $taxable = $this->service->calculate($lines, ($this->config)($attributes + ['service_charge_taxable' => true]));
        $notTaxable = $this->service->calculate($lines, ($this->config)($attributes));

        expect($taxable->serviceCharge)->toBe('1000.00')
            ->and($taxable->serviceChargeTax)->toBe('100.00')
            ->and($taxable->tax)->toBe('1100.00')
            ->and($taxable->total)->toBe('12100.00')
            ->and($notTaxable->serviceChargeTax)->toBe('0.00')
            ->and($notTaxable->tax)->toBe('1000.00')
            ->and($notTaxable->total)->toBe('12000.00');
    });

    it('extracts the item tax from inclusive prices', function () {
        $result = $this->service->calculate(
            [($this->line)('100000.00')],
            ($this->config)(['tax_rate_percent' => '11.00', 'tax_inclusive' => true]),
        );

        expect($result->itemTax)->toBe('9909.91')
            ->and($result->tax)->toBe('9909.91')
            ->and($result->total)->toBe('100000.00');
    });

    it('adds and taxes the service charge on top of inclusive prices', function () {
        $result = $this->service->calculate(
            [($this->line)('100000.00')],
            ($this->config)([
                'tax_rate_percent' => '11.00',
                'service_charge_rate_percent' => '5.00',
                'tax_inclusive' => true,
                'service_charge_taxable' => true,
            ]),
        );

        expect($result->serviceCharge)->toBe('5000.00')
            ->and($result->itemTax)->toBe('9909.91')
            ->and($result->serviceChargeTax)->toBe('550.00')
            ->and($result->tax)->toBe('10459.91')
            ->and($result->total)->toBe('105550.00');
    });

    it('keeps inclusive extraction when the service charge is not taxable', function () {
        $result = $this->service->calculate(
            [($this->line)('100000.00')],
            ($this->config)([
                'tax_rate_percent' => '11.00',
                'service_charge_rate_percent' => '5.00',
                'tax_inclusive' => true,
            ]),
        );

        expect($result->serviceCharge)->toBe('5000.00')
            ->and($result->tax)->toBe('9909.91')
            ->and($result->total)->toBe('105000.00');
    });

    it('taxes the charged service charge, not the unrounded one', function () {
        $result = $this->service->calculate(
            [($this->line)('1000.45')],
            ($this->config)([
                'tax_rate_percent' => '11.00',
                'service_charge_rate_percent' => '10.00',
                'service_charge_taxable' => true,
            ]),
        );

        expect($result->serviceCharge)->toBe('100.05')
            ->and($result->itemTax)->toBe('110.05')
            ->and($result->serviceChargeTax)->toBe('11.01')
            ->and($result->tax)->toBe('121.06')
            ->and($result->total)->toBe('1221.56');
    });

    it('extracts inclusive tax from taxable lines only while taxing the service charge', function () {
        $result = $this->service->calculate(
            [($this->line)('100000.00'), ($this->line)('50000.00', taxable: false)],
            ($this->config)([
                'tax_rate_percent' => '11.00',
                'service_charge_rate_percent' => '5.00',
                'tax_inclusive' => true,
                'service_charge_taxable' => true,
            ]),
        );

        // Grouped: only the taxable group's service charge (5000.00) is taxed.
        expect($result->serviceCharge)->toBe('7500.00')
            ->and($result->itemTax)->toBe('9909.91')
            ->and($result->serviceChargeTax)->toBe('550.00')
            ->and($result->tax)->toBe('10459.91')
            ->and($result->total)->toBe('158050.00');
    });

    it('handles a mixed basket with per-line tax and service charge flags', function () {
        $result = $this->service->calculate(
            [($this->line)('80000.00'), ($this->line)('20000.00', taxable: false)],
            ($this->config)([
                'tax_rate_percent' => '10.00',
                'service_charge_rate_percent' => '5.00',
                'service_charge_taxable' => true,
            ]),
        );

        // Grouped: the 20000 non-taxable line's service charge (1000.00) is
        // not taxed, so the service charge tax is 400.00 instead of 500.00.
        expect($result->subtotal)->toBe('100000.00')
            ->and($result->serviceCharge)->toBe('5000.00')
            ->and($result->itemTax)->toBe('8000.00')
            ->and($result->serviceChargeTax)->toBe('400.00')
            ->and($result->tax)->toBe('8400.00')
            ->and($result->total)->toBe('113400.00');
    });

    it('is independent of line order', function () {
        $attributes = [
            'tax_rate_percent' => '11.00',
            'service_charge_rate_percent' => '5.00',
            'service_charge_taxable' => true,
        ];
        $first = ($this->line)('33333.33');
        $second = ($this->line)('66666.67', taxable: false);

        $ordered = $this->service->calculate([$first, $second], ($this->config)($attributes));
        $reversed = $this->service->calculate([$second, $first], ($this->config)($attributes));

        expect((array) $reversed)->toEqual((array) $ordered);
    });

    it('rounds half a cent away from zero', function () {
        $exclusive = $this->service->calculate(
            [($this->line)('0.05')],
            ($this->config)(['tax_rate_percent' => '10.00']),
        );
        $inclusive = $this->service->calculate(
            [($this->line)('0.01')],
            ($this->config)(['tax_rate_percent' => '100.00', 'tax_inclusive' => true]),
        );

        expect($exclusive->itemTax)->toBe('0.01')
            ->and($inclusive->itemTax)->toBe('0.01');
    });

    it('avoids float drift on decimal amounts', function () {
        $tax = $this->service->calculate(
            [($this->line)('0.15')],
            ($this->config)(['tax_rate_percent' => '10.00']),
        );
        $sum = $this->service->calculate(
            [($this->line)('0.10'), ($this->line)('0.20')],
            ($this->config)(),
        );

        expect($tax->itemTax)->toBe('0.02')
            ->and($sum->subtotal)->toBe('0.30');
    });

    it('supports a 100 percent tax rate', function () {
        $exclusive = $this->service->calculate(
            [($this->line)('100000.00')],
            ($this->config)(['tax_rate_percent' => '100.00']),
        );
        $inclusive = $this->service->calculate(
            [($this->line)('100000.00')],
            ($this->config)(['tax_rate_percent' => '100.00', 'tax_inclusive' => true]),
        );

        expect($exclusive->tax)->toBe('100000.00')
            ->and($exclusive->total)->toBe('200000.00')
            ->and($inclusive->itemTax)->toBe('50000.00')
            ->and($inclusive->total)->toBe('100000.00');
    });

    it('returns zeros for an empty basket but echoes the configuration', function () {
        $result = $this->service->calculate(
            [],
            ($this->config)([
                'tax_rate_percent' => '11.00',
                'service_charge_rate_percent' => '5.00',
                'tax_inclusive' => true,
            ]),
        );

        expect($result->subtotal)->toBe('0.00')
            ->and($result->tax)->toBe('0.00')
            ->and($result->total)->toBe('0.00')
            ->and($result->taxRatePercent)->toBe('11.00')
            ->and($result->serviceChargeRatePercent)->toBe('5.00')
            ->and($result->taxInclusive)->toBeTrue();
    });

    it('formats every money field with two decimals', function () {
        $result = $this->service->calculate(
            [($this->line)('100')],
            ($this->config)([
                'tax_rate_percent' => '10',
                'service_charge_rate_percent' => '5',
            ]),
        );

        expect($result->subtotal)->toBe('100.00')
            ->and($result->serviceCharge)->toBe('5.00')
            ->and($result->itemTax)->toBe('10.00')
            ->and($result->tax)->toBe('10.00')
            ->and($result->total)->toBe('115.00')
            ->and($result->taxRatePercent)->toBe('10.00')
            ->and($result->serviceChargeRatePercent)->toBe('5.00');
    });

    it('handles large rupiah amounts without precision loss', function () {
        $result = $this->service->calculate(
            [($this->line)('999999999.99')],
            ($this->config)(['tax_rate_percent' => '11.00']),
        );

        expect($result->itemTax)->toBe('110000000.00')
            ->and($result->total)->toBe('1109999999.99');
    });

    it('matches the dine_in exclusive scenario of the order PRD', function () {
        $result = $this->service->calculate(
            [($this->line)('78000.00'), ($this->line)('8000.00', taxable: false, serviceChargeable: false)],
            ($this->config)([
                'tax_rate_percent' => '10.00',
                'service_charge_rate_percent' => '5.00',
                'service_charge_taxable' => true,
            ]),
        );

        expect($result->subtotal)->toBe('86000.00')
            ->and($result->serviceCharge)->toBe('3900.00')
            ->and($result->itemTax)->toBe('7800.00')
            ->and($result->serviceChargeTax)->toBe('390.00')
            ->and($result->tax)->toBe('8190.00')
            ->and($result->total)->toBe('98090.00');
    });

    it('matches the gofood inclusive scenario of the order PRD', function () {
        $result = $this->service->calculate(
            [($this->line)('45000.00')],
            ($this->config)([
                'tax_rate_percent' => '10.00',
                'tax_inclusive' => true,
            ]),
        );

        expect($result->itemTax)->toBe('4090.91')
            ->and($result->serviceCharge)->toBe('0.00')
            ->and($result->tax)->toBe('4090.91')
            ->and($result->total)->toBe('45000.00');
    });

    it('matches the inclusive scenario with service charge and tax', function () {
        $result = $this->service->calculate(
            [($this->line)('50000.00')],
            ($this->config)([
                'tax_rate_percent' => '10.00',
                'service_charge_rate_percent' => '5.00',
                'service_charge_taxable' => true,
                'tax_inclusive' => true,
            ]),
        );

        expect($result->itemTax)->toBe('4545.45')
            ->and($result->serviceCharge)->toBe('2500.00')
            ->and($result->serviceChargeTax)->toBe('250.00')
            ->and($result->tax)->toBe('4795.45')
            ->and($result->total)->toBe('52750.00');
    });

    it('rejects a malformed or negative line amount', function (string $amount) {
        expect(fn () => $this->service->calculate([($this->line)($amount)], ($this->config)()))
            ->toThrow(InvalidArgumentException::class);
    })->with(['-0.01', '1e3', '10.001', 'abc', '', '12,50']);

    // Non-numeric and over-precise rates never reach the service: the model's
    // decimal cast rejects or rounds them first (pinned below). These cases
    // cover numeric but out-of-range values.
    it('rejects a rate outside 0..100', function (string $field, string $value) {
        $config = ($this->config)([$field => $value]);

        expect(fn () => $this->service->calculate([($this->line)('10000.00')], $config))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        ['tax_rate_percent', '-1'],
        ['tax_rate_percent', '100.01'],
        ['service_charge_rate_percent', '-1'],
        ['service_charge_rate_percent', '100.01'],
    ]);

    it('never sees an over-precise rate: the model cast rounds it first', function () {
        $result = $this->service->calculate(
            [($this->line)('100.00')],
            ($this->config)(['tax_rate_percent' => '10.999']),
        );

        expect($result->taxRatePercent)->toBe('11.00')
            ->and($result->itemTax)->toBe('11.00');
    });
});
