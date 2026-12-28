<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductModifierGroup;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\SalesChannel;
use App\Models\Unit;
use App\Models\VariantRecipe;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deterministic demo catalog for local/testing (PRD-SR-ORD-001 §12.1).
 *
 * Fixed SKUs, prices and quantities, idempotent on rerun, and it covers the
 * cases the POS UI and E2E need: two-level categories, stocked materials,
 * recipes, required/optional modifiers with rules, both a direct (dine_in)
 * and an aggregator (gofood) channel, one sold-out item and one item with no
 * channel price.
 */
class DemoCatalogSeeder extends Seeder
{
    private const STOCK = '1000.0000';

    /**
     * Bundled 4:3 demo product images (800x600 JPEG), keyed by product SKU.
     *
     * @var array<string, string>
     */
    private const PRODUCT_IMAGES = [
        'PRD-DEMO-NASGOR' => 'nasi-goreng-spesial.jpg',
        'PRD-DEMO-KOPISUSU' => 'kopi-susu.jpg',
        'PRD-DEMO-TEH' => 'es-teh-manis.jpg',
        'PRD-DEMO-KRIPIK' => 'keripik-singkong.jpg',
        'PRD-DEMO-AIR' => 'air-mineral.jpg',
    ];

    /**
     * Fixed material master: sku => [name, unit code, wac per base unit].
     *
     * @var array<string, array{name: string, unit: string, wac: string}>
     */
    private const MATERIALS = [
        'RM-DEMO-RICE' => ['name' => 'Beras Demo', 'unit' => 'G', 'wac' => '12.00'],
        'RM-DEMO-EGG' => ['name' => 'Telur Ayam', 'unit' => 'PCS', 'wac' => '2500.00'],
        'RM-DEMO-OIL' => ['name' => 'Minyak Goreng', 'unit' => 'ML', 'wac' => '18.00'],
        'RM-DEMO-TEA' => ['name' => 'Teh Celup', 'unit' => 'G', 'wac' => '5.00'],
        'RM-DEMO-SUGAR' => ['name' => 'Gula Pasir', 'unit' => 'G', 'wac' => '16.00'],
        'RM-DEMO-COFFEE' => ['name' => 'Kopi Bubuk', 'unit' => 'G', 'wac' => '80.00'],
        'RM-DEMO-MILK' => ['name' => 'Susu UHT', 'unit' => 'ML', 'wac' => '20.00'],
        'RM-DEMO-WATER' => ['name' => 'Air Mineral', 'unit' => 'PCS', 'wac' => '3000.00'],
    ];

    private Outlet $outlet;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('DemoCatalogSeeder is only for local/testing; skipping.');

            return;
        }

        $this->outlet = Outlet::query()->where('code', config('outlet.default_code'))->firstOrFail();

        // Canonical units must exist before materials reference them.
        $this->call(UnitSeeder::class);

        $this->seedCategories();
        $this->seedMaterials();

        $dineIn = $this->channel('dine_in');
        $gofood = $this->channel('gofood');

        $this->activateChannel($dineIn);
        $this->activateChannel($gofood);

        $nasgor = $this->seedNasgor($dineIn, $gofood);
        $kopiSusu = $this->seedKopiSusu($dineIn, $gofood);
        $teh = $this->seedTeh($dineIn, $gofood);
        $keripik = $this->seedKeripik($dineIn, $gofood);
        $air = $this->seedAirMineral($dineIn);

        $this->seedProductImages();

        $this->command?->info(sprintf(
            'Demo catalog seeded: %d products.',
            count([$nasgor, $kopiSusu, $teh, $keripik, $air]),
        ));
    }

    /**
     * Copy the bundled demo images into the catalog disk and attach them to
     * demo products. Idempotent and never replaces a valid admin upload.
     */
    private function seedProductImages(): void
    {
        $disk = Storage::disk((string) config('catalog.media_disk', 'public'));

        foreach (self::PRODUCT_IMAGES as $sku => $filename) {
            $product = Product::query()->where('sku', $sku)->firstOrFail();

            if ($product->image_path !== null && $disk->exists($product->image_path)) {
                continue;
            }

            $path = "products/{$filename}";

            if (! $disk->exists($path)) {
                $source = database_path("seeders/assets/products/{$filename}");

                if (! File::exists($source)) {
                    $this->command?->warn("Demo product image asset missing: {$filename}");

                    continue;
                }

                if (! $disk->put($path, File::get($source))) {
                    throw new RuntimeException("Failed to store demo product image: {$path}");
                }
            }

            if ($product->image_path !== $path) {
                $product->update(['image_path' => $path]);
            }
        }
    }

    private function seedCategories(): void
    {
        $food = ProductCategory::query()->firstOrCreate(
            ['slug' => 'demo-makanan'],
            ['name' => 'Makanan', 'parent_id' => null, 'sort_order' => 0, 'is_active' => true],
        );
        $drink = ProductCategory::query()->firstOrCreate(
            ['slug' => 'demo-minuman'],
            ['name' => 'Minuman', 'parent_id' => null, 'sort_order' => 10, 'is_active' => true],
        );

        foreach ([
            ['demo-makanan-utama', 'Makanan Utama', $food->id, 0],
            ['demo-camilan', 'Camilan', $food->id, 10],
            ['demo-kopi', 'Kopi', $drink->id, 0],
            ['demo-non-kopi', 'Non-Kopi', $drink->id, 10],
        ] as [$slug, $name, $parentId, $sort]) {
            ProductCategory::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'parent_id' => $parentId, 'sort_order' => $sort, 'is_active' => true],
            );
        }
    }

    private function seedMaterials(): void
    {
        $category = RawMaterialCategory::query()->firstOrCreate(
            ['name' => 'Demo Bahan'],
            ['description' => 'Bahan baku katalog demo.'],
        );

        foreach (self::MATERIALS as $sku => $data) {
            $unit = Unit::query()->where('code', $data['unit'])->firstOrFail();

            $material = RawMaterial::query()->firstOrCreate(
                ['sku' => $sku],
                [
                    'category_id' => $category->id,
                    'name' => $data['name'],
                    'unit' => strtolower($data['unit']),
                    'base_unit_id' => $unit->id,
                    'yield_percent' => '100.00',
                    'minimum_stock' => '10.0000',
                    'current_stock' => self::STOCK,
                    'is_active' => true,
                ],
            );

            OutletIngredient::query()->firstOrCreate(
                ['outlet_id' => $this->outlet->id, 'raw_material_id' => $material->id],
                [
                    'stock_qty' => self::STOCK,
                    'minimum_stock' => '10.0000',
                    'wac_unit_cost' => $data['wac'],
                    'inventory_value' => bcmul(self::STOCK, $data['wac'], 4),
                    'needs_cost_baseline' => false,
                ],
            );
        }
    }

    private function channel(string $code): SalesChannel
    {
        return SalesChannel::query()->where('code', $code)->firstOrFail();
    }

    private function activateChannel(SalesChannel $channel): void
    {
        $config = OutletSalesChannel::query()->firstOrCreate(
            ['outlet_id' => $this->outlet->id, 'sales_channel_id' => $channel->id],
            [
                'is_active' => true,
                'commission_percent' => $channel->channel_type === SalesChannel::TYPE_AGGREGATOR ? '20.00' : '0.00',
                'tax_rate_percent' => '0.00',
                'service_charge_rate_percent' => '0.00',
                'tax_inclusive' => $channel->channel_type === SalesChannel::TYPE_AGGREGATOR,
                'service_charge_taxable' => true,
                'version' => 0,
            ],
        );

        if (! $config->is_active) {
            $config->update(['is_active' => true]);
        }
    }

    private function seedNasgor(SalesChannel $dineIn, SalesChannel $gofood): Product
    {
        [$product, $variant] = $this->product(
            sku: 'PRD-DEMO-NASGOR',
            name: 'Nasi Goreng Spesial',
            categorySlug: 'demo-makanan-utama',
            stockMode: 'recipe',
            variantSku: 'VAR-DEMO-NASGOR-REG',
            variantName: 'Regular',
            basePrice: '25000.00',
            channelPrices: [$dineIn->id => '25000.00', $gofood->id => '30000.00'],
        );

        $this->recipe($variant, [
            ['RM-DEMO-RICE', '150.0000'],
            ['RM-DEMO-EGG', '1.0000'],
            ['RM-DEMO-OIL', '10.0000'],
        ]);

        $spice = ModifierGroup::query()->firstOrCreate(
            ['name' => 'Level Pedas'],
            ['selection_type' => 'single', 'min_select' => 1, 'max_select' => 1, 'sort_order' => 0, 'is_active' => true, 'version' => 0],
        );

        $extras = ModifierGroup::query()->firstOrCreate(
            ['name' => 'Tambahan'],
            ['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 2, 'sort_order' => 10, 'is_active' => true, 'version' => 0],
        );

        $this->modifierOption($spice, 'Sedang', '0.00', $dineIn, $gofood);
        $this->modifierOption($spice, 'Pedas', '0.00', $dineIn, $gofood);
        $this->modifierOption($spice, 'Sangat Pedas', '0.00', $dineIn, $gofood);

        $extraEgg = $this->modifierOption($extras, 'Extra Telur', '5000.00', $dineIn, $gofood);
        $extraRice = $this->modifierOption($extras, 'Extra Nasi', '4000.00', $dineIn, $gofood);

        $this->rule($extraEgg, 'RM-DEMO-EGG', 'ADD', '1.0000');
        $this->rule($extraRice, 'RM-DEMO-RICE', 'ADD', '100.0000');

        $this->attachGroup($product, $spice, 0);
        $this->attachGroup($product, $extras, 10);

        return $product;
    }

    private function seedKopiSusu(SalesChannel $dineIn, SalesChannel $gofood): Product
    {
        [$product, $variant] = $this->product(
            sku: 'PRD-DEMO-KOPISUSU',
            name: 'Kopi Susu',
            categorySlug: 'demo-kopi',
            stockMode: 'recipe',
            variantSku: 'VAR-DEMO-KOPISUSU-REG',
            variantName: 'Regular',
            basePrice: '18000.00',
            channelPrices: [$dineIn->id => '18000.00', $gofood->id => '22000.00'],
        );

        $this->recipe($variant, [
            ['RM-DEMO-COFFEE', '15.0000'],
            ['RM-DEMO-MILK', '100.0000'],
            ['RM-DEMO-SUGAR', '10.0000'],
        ]);

        $size = ModifierGroup::query()->firstOrCreate(
            ['name' => 'Ukuran'],
            ['selection_type' => 'single', 'min_select' => 1, 'max_select' => 1, 'sort_order' => 0, 'is_active' => true, 'version' => 0],
        );

        $this->modifierOption($size, 'Regular', '0.00', $dineIn, $gofood);
        $large = $this->modifierOption($size, 'Large', '5000.00', $dineIn, $gofood);

        $this->rule($large, 'RM-DEMO-MILK', 'ADD', '50.0000');
        $this->rule($large, 'RM-DEMO-SUGAR', 'ADD', '5.0000');

        $this->attachGroup($product, $size, 0);

        return $product;
    }

    private function seedTeh(SalesChannel $dineIn, SalesChannel $gofood): Product
    {
        [$product, $variant] = $this->product(
            sku: 'PRD-DEMO-TEH',
            name: 'Es Teh Manis',
            categorySlug: 'demo-non-kopi',
            stockMode: 'recipe',
            variantSku: 'VAR-DEMO-TEH-REG',
            variantName: 'Regular',
            basePrice: '8000.00',
            channelPrices: [$dineIn->id => '8000.00', $gofood->id => '10000.00'],
        );

        $this->recipe($variant, [
            ['RM-DEMO-TEA', '5.0000'],
            ['RM-DEMO-SUGAR', '20.0000'],
        ]);

        return $product;
    }

    private function seedKeripik(SalesChannel $dineIn, SalesChannel $gofood): Product
    {
        // Deliberately sold out at the outlet: visible in the catalog but not
        // orderable (409 catalog_changed if forced into a checkout).
        [$product, $variant] = $this->product(
            sku: 'PRD-DEMO-KRIPIK',
            name: 'Keripik Singkong',
            categorySlug: 'demo-camilan',
            stockMode: 'none',
            variantSku: 'VAR-DEMO-KRIPIK-REG',
            variantName: 'Regular',
            basePrice: '10000.00',
            channelPrices: [$dineIn->id => '10000.00', $gofood->id => '12000.00'],
            outletAvailable: false,
            outletUnavailableReason: 'Sedang habis',
        );

        return $product;
    }

    private function seedAirMineral(SalesChannel $dineIn): Product
    {
        // No OutletVariantChannelPrice for gofood on purpose: the item exists
        // at the outlet but is hidden on that channel (channel_price_missing).
        [$product] = $this->product(
            sku: 'PRD-DEMO-AIR',
            name: 'Air Mineral',
            categorySlug: 'demo-non-kopi',
            stockMode: 'none',
            variantSku: 'VAR-DEMO-AIR-REG',
            variantName: 'Regular',
            basePrice: '5000.00',
            channelPrices: [$dineIn->id => '5000.00'],
        );

        return $product;
    }

    /**
     * @param  array<int, string>  $channelPrices  sales channel id => price
     * @return array{0: Product, 1: ProductVariant}
     */
    private function product(
        string $sku,
        string $name,
        string $categorySlug,
        string $stockMode,
        string $variantSku,
        string $variantName,
        string $basePrice,
        array $channelPrices,
        bool $outletAvailable = true,
        ?string $outletUnavailableReason = null,
    ): array {
        $category = ProductCategory::query()->where('slug', $categorySlug)->firstOrFail();

        $product = Product::query()->firstOrCreate(
            ['sku' => $sku],
            [
                'category_id' => $category->id,
                'name' => $name,
                'stock_mode' => $stockMode,
                'is_taxable' => true,
                'is_service_chargeable' => true,
                'is_active' => true,
                'sort_order' => 0,
                'description' => 'Demo catalog item.',
            ],
        );

        $variant = ProductVariant::query()->firstOrCreate(
            ['sku' => $variantSku],
            [
                'product_id' => $product->id,
                'name' => $variantName,
                'default_price' => $basePrice,
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 0,
            ],
        );

        OutletProductVariant::query()->updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'product_variant_id' => $variant->id],
            [
                'price' => $basePrice,
                'is_available' => $outletAvailable,
                'unavailable_reason' => $outletUnavailableReason,
            ],
        );

        foreach ($channelPrices as $channelId => $price) {
            OutletVariantChannelPrice::query()->updateOrCreate(
                [
                    'outlet_id' => $this->outlet->id,
                    'product_variant_id' => $variant->id,
                    'sales_channel_id' => $channelId,
                ],
                [
                    'price' => $price,
                    'is_available_on_channel' => true,
                    'unavailable_reason' => null,
                    'version' => 0,
                ],
            );
        }

        return [$product, $variant];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $lines  [material sku, net qty]
     */
    private function recipe(ProductVariant $variant, array $lines): void
    {
        foreach ($lines as $index => [$sku, $netQty]) {
            $material = $this->material($sku);

            VariantRecipe::query()->updateOrCreate(
                ['product_variant_id' => $variant->id, 'raw_material_id' => $material->id],
                [
                    'unit_id' => $material->base_unit_id,
                    'net_qty' => $netQty,
                    'sort_order' => $index,
                ],
            );
        }
    }

    private function material(string $sku): RawMaterial
    {
        return RawMaterial::query()->where('sku', $sku)->firstOrFail();
    }

    private function modifierOption(
        ModifierGroup $group,
        string $name,
        string $delta,
        SalesChannel $dineIn,
        SalesChannel $gofood,
    ): ModifierOption {
        $option = ModifierOption::query()->firstOrCreate(
            ['modifier_group_id' => $group->id, 'name' => $name],
            [
                'default_price_delta' => '0.00',
                'sort_order' => 0,
                'is_active' => true,
                'version' => 0,
            ],
        );

        OutletModifierOption::query()->updateOrCreate(
            ['outlet_id' => $this->outlet->id, 'modifier_option_id' => $option->id],
            ['price_delta' => $delta, 'is_available' => true, 'unavailable_reason' => null],
        );

        foreach ([$dineIn, $gofood] as $channel) {
            OutletModifierChannelPrice::query()->updateOrCreate(
                [
                    'outlet_id' => $this->outlet->id,
                    'modifier_option_id' => $option->id,
                    'sales_channel_id' => $channel->id,
                ],
                [
                    'price_delta' => $delta,
                    'is_available_on_channel' => true,
                    'unavailable_reason' => null,
                    'version' => 0,
                ],
            );
        }

        return $option;
    }

    private function rule(ModifierOption $option, string $materialSku, string $action, string $qty): void
    {
        $material = $this->material($materialSku);

        ModifierRecipeRule::query()->updateOrCreate(
            ['modifier_option_id' => $option->id, 'target_raw_material_id' => $material->id],
            [
                'action' => $action,
                'replacement_raw_material_id' => null,
                'qty' => $qty,
                'unit_id' => $action === 'ADD' ? $material->base_unit_id : null,
            ],
        );
    }

    private function attachGroup(Product $product, ModifierGroup $group, int $sortOrder): void
    {
        ProductModifierGroup::query()->updateOrCreate(
            ['product_id' => $product->id, 'modifier_group_id' => $group->id],
            ['min_select_override' => null, 'max_select_override' => null, 'sort_order' => $sortOrder],
        );
    }
}
