<?php

use App\Exceptions\OutletNotAvailableException;
use App\Models\Outlet;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('OutletContext', function () {

    it('resolves the configured default outlet by code', function () {
        $context = app(OutletContext::class);

        expect($context->outlet()->code)->toBe('OUTLET-01')
            ->and($context->outlet()->is_active)->toBeTrue();
    });

    it('still resolves the configured code when another outlet exists', function () {
        Outlet::factory()->create(['code' => 'OUTLET-02']);

        expect(app(OutletContext::class)->outlet()->code)->toBe('OUTLET-01');
    });

    it('follows the configured code instead of the first outlet in the table', function () {
        Outlet::factory()->create(['code' => 'OUTLET-02']);
        config()->set('outlet.default_code', 'OUTLET-02');

        expect(app(OutletContext::class)->outlet()->code)->toBe('OUTLET-02');
    });

    it('rejects an inactive default outlet', function () {
        Outlet::query()->where('code', 'OUTLET-01')->update(['is_active' => false]);

        expect(fn () => app(OutletContext::class)->outlet())
            ->toThrow(OutletNotAvailableException::class);
    });

    it('rejects a missing default outlet', function () {
        config()->set('outlet.default_code', 'OUTLET-99');

        expect(fn () => app(OutletContext::class)->outlet())
            ->toThrow(OutletNotAvailableException::class);
    });

    it('returns the outlet id as an integer', function () {
        $context = app(OutletContext::class);
        $outletId = Outlet::query()->where('code', 'OUTLET-01')->value('id');

        expect($context->id())->toBeInt()->toBe((int) $outletId);
    });

    it('caches the resolved outlet within the request scope', function () {
        $context = app(OutletContext::class);

        expect($context->outlet())->toBe($context->outlet());
    });

    it('is registered as a scoped binding, not a singleton', function () {
        $first = app(OutletContext::class);
        $sameScope = app(OutletContext::class);

        app()->forgetScopedInstances();

        $nextScope = app(OutletContext::class);

        expect($sameScope)->toBe($first)
            ->and($nextScope)->not->toBe($first);
    });
});
