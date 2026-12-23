<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeResolverService;
use App\Support\OutletContext;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(DemoCatalogSeeder::class);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value]);

    CashierShift::factory()->create([
        'outlet_id' => $this->outlet->id,
        'user_id' => $this->cashier->id,
        'shift_id' => Shift::factory()->create()->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    Sanctum::actingAs($this->cashier);
});

describe('DemoCatalogSeeder', function () {

    it('is deterministic and idempotent on rerun', function () {
        $counts = fn (): array => [
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'materials' => RawMaterial::query()->where('sku', 'like', 'RM-DEMO-%')->count(),
            'recipes' => VariantRecipe::query()->count(),
        ];

        $before = $counts();
        $this->seed(DemoCatalogSeeder::class);

        expect($counts())->toBe($before);
    });

    it('serves the demo menu on dine-in with a sold-out item and required modifiers', function () {
        $dineIn = SalesChannel::query()->where('code', 'dine_in')->firstOrFail();

        $products = collect(
            $this->getJson("/api/v1/pos/catalog?channel_id={$dineIn->id}")->assertOk()->json('data')
        )->keyBy('name');

        expect($products->keys()->all())->toContain(
            'Nasi Goreng Spesial',
            'Kopi Susu',
            'Es Teh Manis',
            'Keripik Singkong',
            'Air Mineral',
        );

        $keripik = collect($products['Keripik Singkong']['variants'])->first();

        expect($keripik['status'])->toBe('outlet_sold_out');

        $nasgor = collect($products['Nasi Goreng Spesial']['variants'])->first();
        $groups = collect($nasgor['modifier_groups'])->keyBy('name');

        expect($groups->keys()->all())->toContain('Level Pedas', 'Tambahan')
            ->and($groups['Level Pedas']['effective_min_select'])->toBe(1)
            ->and($groups['Level Pedas']['options'])->toHaveCount(3)
            ->and($nasgor['is_orderable'])->toBeTrue();
    });

    it('hides the item without an explicit gofood price', function () {
        $gofood = SalesChannel::query()->where('code', 'gofood')->firstOrFail();

        $names = collect(
            $this->getJson("/api/v1/pos/catalog?channel_id={$gofood->id}")->assertOk()->json('data')
        )->pluck('name');

        expect($names->all())->toContain('Nasi Goreng Spesial')
            ->and($names->all())->not->toContain('Air Mineral');
    });

    it('resolves the demo recipes including modifier ADD rules', function () {
        app(OutletContext::class)->useOutlet($this->outlet);

        $variant = ProductVariant::query()->where('sku', 'VAR-DEMO-NASGOR-REG')->firstOrFail();
        $extraEgg = ModifierOption::query()->where('name', 'Extra Telur')->firstOrFail();

        $resolved = app(RecipeResolverService::class)->resolveWithModifiers($variant, [$extraEgg]);
        $components = collect($resolved->components)->keyBy('rawMaterialId');

        $rice = RawMaterial::query()->where('sku', 'RM-DEMO-RICE')->firstOrFail();
        $egg = RawMaterial::query()->where('sku', 'RM-DEMO-EGG')->firstOrFail();

        expect($resolved->stockMode)->toBe('recipe')
            ->and($components[$rice->id]->netQtyBase)->toBe('150.0000')
            ->and($components[$egg->id]->netQtyBase)->toBe('2.0000');
    });
});
