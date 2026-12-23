<?php

use App\Models\OutletSalesChannel;
use App\Services\Order\OrderPricingService;
use App\Services\SalesChannel\ChannelTaxService;

beforeEach(function () {
    $this->service = new OrderPricingService(new ChannelTaxService);

    $this->channel = fn (array $attributes = []): OutletSalesChannel => new OutletSalesChannel(array_merge([
        'commission_percent' => '0.00',
        'tax_rate_percent' => '0.00',
        'service_charge_rate_percent' => '0.00',
        'tax_inclusive' => false,
        'service_charge_taxable' => false,
    ], $attributes));

    $this->line = fn (array $overrides = []): array => array_merge([
        'unit_price' => '10000.00',
        'quantity' => 1,
        'is_taxable' => true,
        'is_service_chargeable' => true,
        'unit_hpp' => '3000.00',
        'hpp_status' => 'complete',
    ], $overrides);
});

describe('OrderPricingService', function () {

    it('matches the dine_in exclusive scenario', function () {
        $result = $this->service->price([
            ($this->line)(['unit_price' => '39000.00', 'quantity' => 2, 'unit_hpp' => '13200.00']),
            ($this->line)([
                'unit_price' => '8000.00',
                'is_taxable' => false,
                'is_service_chargeable' => false,
            ]),
        ], ($this->channel)([
            'tax_rate_percent' => '10.00',
            'service_charge_rate_percent' => '5.00',
            'service_charge_taxable' => true,
        ]));

        expect($result->subtotalAmount)->toBe('86000.00')
            ->and($result->serviceChargeAmount)->toBe('3900.00')
            ->and($result->itemTaxAmount)->toBe('7800.00')
            ->and($result->serviceChargeTaxAmount)->toBe('390.00')
            ->and($result->taxAmount)->toBe('8190.00')
            ->and($result->grandTotal)->toBe('98090.00')
            ->and($result->commissionAmount)->toBe('0.00')
            ->and($result->netProceeds)->toBe('86000.00')
            ->and($result->merchantPayoutEstimate)->toBe('98090.00')
            ->and($result->totalHpp)->toBe('29400.00')
            ->and($result->hppStatus)->toBe('complete');
    });

    it('matches the gofood inclusive scenario with commission', function () {
        $result = $this->service->price([
            ($this->line)(['unit_price' => '45000.00', 'unit_hpp' => '13200.00']),
        ], ($this->channel)([
            'tax_rate_percent' => '10.00',
            'commission_percent' => '20.00',
            'tax_inclusive' => true,
        ]));

        expect($result->itemTaxAmount)->toBe('4090.91')
            ->and($result->grandTotal)->toBe('45000.00')
            ->and($result->commissionAmount)->toBe('9000.00')
            ->and($result->netProceeds)->toBe('36000.00')
            ->and($result->merchantPayoutEstimate)->toBe('36000.00');
    });

    it('hides the total HPP unless costing is complete', function () {
        $result = $this->service->price([
            ($this->line)(['unit_hpp' => null, 'hpp_status' => 'incomplete']),
        ], ($this->channel)());

        expect($result->totalHpp)->toBeNull()
            ->and($result->hppStatus)->toBe('incomplete');
    });

    it('gives missing_recipe precedence over incomplete', function () {
        $result = $this->service->price([
            ($this->line)(['unit_hpp' => null, 'hpp_status' => 'incomplete']),
            ($this->line)(['unit_hpp' => null, 'hpp_status' => 'missing_recipe']),
        ], ($this->channel)());

        expect($result->hppStatus)->toBe('missing_recipe');
    });
});
