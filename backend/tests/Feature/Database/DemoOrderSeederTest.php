<?php

use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\CashierShiftHandover;
use App\Models\CashierShiftReconciliation;
use App\Models\Order;
use App\Models\StockMovement;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoOrderSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');

    $this->seed([UserSeeder::class, DemoCatalogSeeder::class]);
});

describe('DemoOrderSeeder', function () {

    it('creates 14 days of closed shifts with orders, cash movements and reconciliations', function () {
        $this->seed(DemoOrderSeeder::class);

        expect(Order::query()->count())->toBeGreaterThan(28)
            ->and(CashierShift::query()->where('notes', 'Demo order seed')->count())->toBe(14)
            ->and(CashierShiftReconciliation::query()->count())->toBe(14)
            ->and(CashierShiftCashMovement::query()->count())->toBeGreaterThan(0)
            ->and(CashierShiftHandover::query()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBeGreaterThan(0);

        // Never leaves an open shift behind for the POS E2E.
        expect(CashierShift::query()->where('notes', 'Demo order seed')->where('status', CashierShift::STATUS_OPEN)->exists())->toBeFalse();
    });

    it('covers the report variations: one short shift, one missing recipe and one post-close void', function () {
        $this->seed(DemoOrderSeeder::class);

        $short = CashierShiftReconciliation::query()->where('variance', '<', 0)->where('variance', '!=', 0)->first();
        $missing = Order::query()->where('hpp_status', 'missing_recipe')->first();
        $postClose = Order::query()
            ->whereNotNull('voided_at')
            ->whereHas('cashierShift', fn ($query) => $query->whereColumn('orders.voided_at', '>', 'cashier_shifts.ended_at'))
            ->first();

        expect($short)->not->toBeNull()
            ->and($short->variance)->toBe('-5000.00')
            ->and($short->requires_variance_note)->toBeTrue()
            ->and($missing)->not->toBeNull()
            ->and($missing->total_hpp_snapshot)->toBeNull()
            ->and($missing->has_stock_warning)->toBeTrue()
            ->and($postClose)->not->toBeNull();
    });

    it('is idempotent on rerun', function () {
        $this->seed(DemoOrderSeeder::class);

        $counts = fn (): array => [
            'orders' => Order::query()->count(),
            'shifts' => CashierShift::query()->count(),
            'reconciliations' => CashierShiftReconciliation::query()->count(),
            'movements' => CashierShiftCashMovement::query()->count(),
            'handovers' => CashierShiftHandover::query()->count(),
            'stock' => StockMovement::query()->count(),
        ];

        $before = $counts();
        $this->seed(DemoOrderSeeder::class);

        expect($counts())->toBe($before);
    });

    it('writes nothing outside local/testing', function () {
        $original = app()->environment();

        try {
            app()->detectEnvironment(fn (): string => 'production');
            $before = Order::query()->count();

            // Direct instantiation: seeding through artisan would trigger the
            // production confirmation prompt before the seeder guard runs.
            (new DemoOrderSeeder)->run();

            expect(Order::query()->count())->toBe($before);
        } finally {
            app()->detectEnvironment(fn (): string => $original);
        }
    });
});
