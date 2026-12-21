<?php

use App\Enums\Role;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

/**
 * Lock statements recorded while a callback runs, in execution order.
 *
 * @return list<array{query: string, bindings: array<int, mixed>}>
 */
function recipeLockStatements(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    return collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1)
        ->map(fn (array $query): array => [
            'query' => $query['query'],
            'bindings' => $query['bindings'],
        ])
        ->values()
        ->all();
}

/**
 * Primary table a locking statement targets (the first FROM/UPDATE table),
 * so subqueries in WHERE do not look like the locked table.
 */
function recipeLockTargetTable(string $sql): ?string
{
    if (preg_match('/\bfrom\s+"?([a-z_][a-z0-9_]*)"?/i', $sql, $matches) === 1) {
        return strtolower($matches[1]);
    }

    if (preg_match('/\bupdate\s+"?([a-z_][a-z0-9_]*)"?/i', $sql, $matches) === 1) {
        return strtolower($matches[1]);
    }

    return null;
}

function recipeLockIndexForTable(array $statements, string $table): ?int
{
    foreach ($statements as $index => $statement) {
        if (recipeLockTargetTable($statement['query']) === $table) {
            return $index;
        }
    }

    return null;
}

/**
 * @param  list<array{query: string, bindings: array<int, mixed>}>  $statements
 */
function recipeLockStatementsForTable(array $statements, string $table): array
{
    return array_values(array_filter(
        $statements,
        fn (array $statement): bool => recipeLockTargetTable($statement['query']) === $table
    ));
}

/**
 * All select queries recorded while a callback runs.
 *
 * @return list<array{query: string, bindings: array<int, mixed>}>
 */
function recipeQueriesWhile(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    return collect(DB::getQueryLog())
        ->map(fn (array $query): array => [
            'query' => $query['query'],
            'bindings' => $query['bindings'],
        ])
        ->values()
        ->all();
}

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
    ]);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->karton = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);

    $this->materialCategory = RawMaterialCategory::factory()->create();
    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->materialCategory->id,
        'unit' => 'g',
        'base_unit_id' => $this->gram->id,
        'yield_percent' => '100',
        'is_active' => true,
    ]);

    $this->productCategory = ProductCategory::factory()->create();
    $this->product = Product::factory()->create([
        'category_id' => $this->productCategory->id,
        'stock_mode' => 'recipe',
    ]);
    $this->variant = ProductVariant::factory()->create([
        'product_id' => $this->product->id,
        'name' => 'Regular',
    ]);

    Sanctum::actingAs($this->admin);
});

describe('guard lock order', function () {

    it('locks affected variants before the raw material subject', function () {
        DB::table('variant_recipes')->insert([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->gram->id,
            'net_qty' => '10.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statements = recipeLockStatements(fn () => $this->putJson(
            "/api/v1/backoffice/inventory/materials/{$this->material->id}",
            [
                'category_id' => $this->materialCategory->id,
                'sku' => $this->material->sku,
                'name' => $this->material->name,
                'unit' => 'g',
                'minimum_stock' => 10,
                'base_unit_id' => $this->gram->id,
                'is_active' => false,
            ]
        )->assertStatus(Response::HTTP_CONFLICT));

        $variantIndex = recipeLockIndexForTable($statements, 'product_variants');
        $materialIndex = recipeLockIndexForTable($statements, 'raw_materials');

        expect($variantIndex)->not->toBeNull()
            ->and($materialIndex)->not->toBeNull()
            ->and($variantIndex)->toBeLessThan($materialIndex);

        $variantLocks = recipeLockStatementsForTable($statements, 'product_variants');
        expect($variantLocks)->not->toBeEmpty();

        foreach ($variantLocks as $lock) {
            $sql = strtolower($lock['query']);
            expect($sql)
                ->not->toContain('distinct')
                ->not->toContain('group by')
                ->not->toContain('left join')
                ->toMatch('/order by\s+("?[\w]+"?\.)?"id"\s+asc/');
        }
    });

    it('locks affected variants before the unit subject', function () {
        DB::table('variant_recipes')->insert([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->kilogram->id,
            'net_qty' => '1.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statements = recipeLockStatements(fn () => $this->putJson(
            "/api/v1/backoffice/inventory/units/{$this->kilogram->id}",
            [
                'code' => $this->kilogram->code,
                'name' => $this->kilogram->name,
                'dimension' => $this->kilogram->dimension,
                'is_active' => false,
            ]
        )->assertStatus(Response::HTTP_CONFLICT));

        $variantIndex = recipeLockIndexForTable($statements, 'product_variants');
        $unitIndex = recipeLockIndexForTable($statements, 'units');

        expect($variantIndex)->not->toBeNull()
            ->and($unitIndex)->not->toBeNull()
            ->and($variantIndex)->toBeLessThan($unitIndex);
    });

    it('locks affected variants before the conversion and its units', function () {
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);

        DB::table('variant_recipes')->insert([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->kilogram->id,
            'net_qty' => '1.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statements = recipeLockStatements(fn () => $this->deleteJson(
            "/api/v1/backoffice/inventory/unit-conversions/{$conversion->id}"
        )->assertStatus(Response::HTTP_CONFLICT));

        $variantIndex = recipeLockIndexForTable($statements, 'product_variants');
        $unitIndex = recipeLockIndexForTable($statements, 'units');
        $conversionIndex = recipeLockIndexForTable($statements, 'unit_conversions');

        expect($variantIndex)->not->toBeNull()
            ->and($unitIndex)->not->toBeNull()
            ->and($conversionIndex)->not->toBeNull()
            ->and($variantIndex)->toBeLessThan($unitIndex)
            ->and($unitIndex)->toBeLessThan($conversionIndex);
    });

    it('keeps the stock mode guard product-first while locking affected variants', function () {
        DB::table('variant_recipes')->insert([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->gram->id,
            'net_qty' => '10.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statements = recipeLockStatements(fn () => $this->putJson(
            "/api/v1/backoffice/catalog/products/{$this->product->id}",
            ['stock_mode' => 'none']
        )->assertStatus(Response::HTTP_CONFLICT));

        $productIndex = recipeLockIndexForTable($statements, 'products');
        $variantIndex = recipeLockIndexForTable($statements, 'product_variants');

        expect($productIndex)->not->toBeNull()
            ->and($variantIndex)->not->toBeNull()
            ->and($productIndex)->toBeLessThan($variantIndex);
    });

    it('returns 409 without locking a variant first seen by the re-check', function () {
        DB::table('variant_recipes')->insert([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->gram->id,
            'net_qty' => '10.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $secondProduct = Product::factory()->create([
            'category_id' => $this->productCategory->id,
            'stock_mode' => 'recipe',
        ]);
        $newVariant = ProductVariant::factory()->create([
            'product_id' => $secondProduct->id,
            'name' => 'Late Variant',
        ]);

        $inserted = false;

        DB::listen(function (QueryExecuted $query) use (&$inserted, $newVariant): void {
            if ($inserted) {
                return;
            }

            $sql = $query->sql;

            if (! str_contains($sql, 'from "variant_recipes"')
                || ! str_contains($sql, 'join "product_variants"')
                || preg_match('/\bfor\s+(?:update|share)\b/i', $sql) === 1) {
                return;
            }

            $inserted = true;

            DB::table('variant_recipes')->insert([
                'product_variant_id' => $newVariant->id,
                'raw_material_id' => $this->material->id,
                'unit_id' => $this->gram->id,
                'net_qty' => '5.0000',
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $response = null;

        $statements = recipeLockStatements(function () use (&$response): void {
            $response = $this->putJson(
                "/api/v1/backoffice/inventory/materials/{$this->material->id}",
                [
                    'category_id' => $this->materialCategory->id,
                    'sku' => $this->material->sku,
                    'name' => $this->material->name,
                    'unit' => 'g',
                    'minimum_stock' => 10,
                    'base_unit_id' => $this->gram->id,
                    'is_active' => false,
                ]
            );
        });

        expect($inserted)->toBeTrue()
            ->and($response)->not->toBeNull()
            ->and($response->status())->toBe(Response::HTTP_CONFLICT)
            ->and($response->json('errors.affected_variants'))
            ->toContainEqual([
                'product_id' => $secondProduct->id,
                'product_name' => $secondProduct->name,
                'variant_id' => $newVariant->id,
                'variant_sku' => $newVariant->sku,
                'variant_name' => $newVariant->name,
            ]);

        $variantLocks = recipeLockStatementsForTable($statements, 'product_variants');

        expect($variantLocks)->not->toBeEmpty();

        foreach ($variantLocks as $lock) {
            expect($lock['bindings'])->not->toContain($newVariant->id);
        }
    });
});

describe('recipe write locks', function () {

    it('locks raw materials and conversion path edges in ascending id order before insert', function () {
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);

        $secondMaterial = RawMaterial::factory()->create([
            'category_id' => $this->materialCategory->id,
            'unit' => 'g',
            'base_unit_id' => $this->gram->id,
            'yield_percent' => '100',
            'is_active' => true,
        ]);

        $queries = recipeQueriesWhile(fn () => $this->putJson(
            "/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe",
            [
                'expected_version' => 0,
                'items' => [
                    ['raw_material_id' => $secondMaterial->id, 'unit_id' => $this->karton->id, 'net_qty' => '1'],
                    ['raw_material_id' => $this->material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
                ],
            ]
        )->assertOk());

        $materialLocks = array_values(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], 'from "raw_materials"')
                && preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1
        ));
        $unitLocks = array_values(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], 'from "units"')
                && preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1
        ));
        $conversionLocks = array_values(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], 'from "unit_conversions"')
                && preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1
        ));

        expect($materialLocks)->toHaveCount(1)
            ->and($unitLocks)->toHaveCount(1)
            ->and($conversionLocks)->toHaveCount(1)
            ->and(strtolower($materialLocks[0]['query']))->toContain('order by "id" asc')
            ->and(strtolower($materialLocks[0]['query']))->toContain('for share')
            ->and($materialLocks[0]['bindings'])->toBe([$this->material->id, $secondMaterial->id])
            ->and(strtolower($unitLocks[0]['query']))->toContain('order by "id" asc')
            ->and(strtolower($unitLocks[0]['query']))->toContain('for share')
            ->and(strtolower($conversionLocks[0]['query']))->toContain('order by "id" asc')
            ->and(strtolower($conversionLocks[0]['query']))->toContain('for share')
            ->and($conversionLocks[0]['bindings'])->toContain($conversion->id);

        $materialLockPosition = null;
        $unitLockPosition = null;
        $conversionLockPosition = null;
        $insertPosition = null;

        foreach ($queries as $index => $query) {
            $sql = $query['query'];

            if (preg_match('/\bfor\s+(?:update|share)\b/i', $sql) === 1) {
                if (str_contains($sql, 'from "raw_materials"') && $materialLockPosition === null) {
                    $materialLockPosition = $index;
                }

                if (str_contains($sql, 'from "units"') && $unitLockPosition === null) {
                    $unitLockPosition = $index;
                }

                if (str_contains($sql, 'from "unit_conversions"') && $conversionLockPosition === null) {
                    $conversionLockPosition = $index;
                }
            }

            if (str_contains(strtolower($sql), 'insert into "variant_recipes"') && $insertPosition === null) {
                $insertPosition = $index;
            }
        }

        expect($materialLockPosition)->not->toBeNull()
            ->and($unitLockPosition)->not->toBeNull()
            ->and($conversionLockPosition)->not->toBeNull()
            ->and($insertPosition)->not->toBeNull()
            ->and($materialLockPosition)->toBeLessThan($unitLockPosition)
            ->and($unitLockPosition)->toBeLessThan($conversionLockPosition)
            ->and($conversionLockPosition)->toBeLessThan($insertPosition);
    });

    it('rechecks material state after locking and rejects a material deactivated during validation', function () {
        $triggered = false;

        DB::listen(function (QueryExecuted $query) use (&$triggered): void {
            if ($triggered) {
                return;
            }

            $sql = $query->sql;

            if (! str_contains($sql, 'from "raw_materials"') || ! str_contains($sql, '"is_active"')) {
                return;
            }

            $triggered = true;

            DB::table('raw_materials')
                ->where('id', $this->material->id)
                ->update(['is_active' => false]);
        });

        $this->putJson("/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe", [
            'expected_version' => 0,
            'items' => [
                ['raw_material_id' => $this->material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.raw_material_id']);

        expect($triggered)->toBeTrue()
            ->and(DB::table('variant_recipes')->where('product_variant_id', $this->variant->id)->count())->toBe(0)
            ->and(DB::table('product_variants')->where('id', $this->variant->id)->value('recipe_version'))->toBe(0);
    });

    it('rejects a material soft-deleted between validation and the write lock', function () {
        $triggered = false;

        DB::listen(function (QueryExecuted $query) use (&$triggered): void {
            if ($triggered) {
                return;
            }

            $sql = $query->sql;

            if (! str_contains($sql, 'from "raw_materials"') || ! str_contains($sql, '"is_active"')) {
                return;
            }

            $triggered = true;

            DB::table('raw_materials')
                ->where('id', $this->material->id)
                ->update(['deleted_at' => now()]);
        });

        $this->putJson("/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe", [
            'expected_version' => 0,
            'items' => [
                ['raw_material_id' => $this->material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.raw_material_id']);

        expect($triggered)->toBeTrue()
            ->and(DB::table('variant_recipes')->where('product_variant_id', $this->variant->id)->count())->toBe(0)
            ->and(DB::table('product_variants')->where('id', $this->variant->id)->value('recipe_version'))->toBe(0);
    });

    it('uses the locked material base unit when validating the conversion path', function () {
        $triggered = false;

        DB::listen(function (QueryExecuted $query) use (&$triggered): void {
            if ($triggered) {
                return;
            }

            $sql = $query->sql;

            if (! str_contains($sql, 'from "product_variants"')
                || preg_match('/\bfor update\b/i', $sql) !== 1) {
                return;
            }

            $triggered = true;

            DB::table('raw_materials')
                ->where('id', $this->material->id)
                ->update(['base_unit_id' => $this->karton->id]);
        });

        $this->putJson("/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe", [
            'expected_version' => 0,
            'items' => [
                ['raw_material_id' => $this->material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_id']);

        expect($triggered)->toBeTrue()
            ->and(DB::table('variant_recipes')->where('product_variant_id', $this->variant->id)->count())->toBe(0)
            ->and(DB::table('product_variants')->where('id', $this->variant->id)->value('recipe_version'))->toBe(0);
    });

    it('rejects a conversion path deactivated before the conversion lock is acquired', function () {
        $lineUnit = Unit::factory()->create(['code' => 'LINE-UNIT', 'dimension' => 'mass']);

        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $lineUnit->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);

        $conversionQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$conversionQueries, $conversion): void {
            $sql = $query->sql;

            if (! str_contains($sql, 'from "unit_conversions"')) {
                return;
            }

            $conversionQueries++;

            if ($conversionQueries !== 2) {
                return;
            }

            DB::table('unit_conversions')
                ->where('id', $conversion->id)
                ->update(['is_active' => false]);
        });

        $this->putJson("/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe", [
            'expected_version' => 0,
            'items' => [
                ['raw_material_id' => $this->material->id, 'unit_id' => $lineUnit->id, 'net_qty' => '1'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_id']);

        expect($conversionQueries)->toBeGreaterThanOrEqual(2)
            ->and(DB::table('variant_recipes')->where('product_variant_id', $this->variant->id)->count())->toBe(0)
            ->and(DB::table('product_variants')->where('id', $this->variant->id)->value('recipe_version'))->toBe(0);
    });

    it('locks raw materials and conversion path edges ascending before the copy insert', function () {
        $source = ProductVariant::factory()->create([
            'product_id' => Product::factory()->create([
                'category_id' => $this->productCategory->id,
                'stock_mode' => 'recipe',
            ])->id,
            'name' => 'Source',
        ]);

        $secondMaterial = RawMaterial::factory()->create([
            'category_id' => $this->materialCategory->id,
            'unit' => 'g',
            'base_unit_id' => $this->gram->id,
            'yield_percent' => '100',
            'is_active' => true,
        ]);
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);

        DB::table('variant_recipes')->insert([
            [
                'product_variant_id' => $source->id,
                'raw_material_id' => $secondMaterial->id,
                'unit_id' => $this->karton->id,
                'net_qty' => '1.0000',
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'product_variant_id' => $source->id,
                'raw_material_id' => $this->material->id,
                'unit_id' => $this->gram->id,
                'net_qty' => '10.0000',
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $queries = recipeQueriesWhile(fn () => $this->postJson(
            "/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe/copy",
            [
                'source_variant_id' => $source->id,
                'expected_version' => 0,
            ]
        )->assertOk());

        $materialLocks = array_values(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], 'from "raw_materials"')
                && preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1
        ));
        $conversionLocks = array_values(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], 'from "unit_conversions"')
                && preg_match('/\bfor\s+(?:update|share)\b/i', $query['query']) === 1
        ));

        expect($materialLocks)->toHaveCount(1)
            ->and($materialLocks[0]['bindings'])->toBe([$this->material->id, $secondMaterial->id])
            ->and(strtolower($materialLocks[0]['query']))->toContain('order by "id" asc')
            ->and($conversionLocks)->toHaveCount(1)
            ->and($conversionLocks[0]['bindings'])->toContain($conversion->id);

        $lockPosition = array_search($materialLocks[0], $queries, true);
        $insertPosition = null;

        foreach ($queries as $index => $query) {
            if (str_contains(strtolower($query['query']), 'insert into "variant_recipes"')) {
                $insertPosition = $index;
                break;
            }
        }

        expect($lockPosition)->not->toBeFalse()
            ->and($insertPosition)->not->toBeNull()
            ->and($lockPosition)->toBeLessThan($insertPosition);
    });

    it('rechecks copied materials after locking them', function () {
        $source = ProductVariant::factory()->create([
            'product_id' => Product::factory()->create([
                'category_id' => $this->productCategory->id,
                'stock_mode' => 'recipe',
            ])->id,
            'name' => 'Source',
        ]);

        DB::table('variant_recipes')->insert([
            'product_variant_id' => $source->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->gram->id,
            'net_qty' => '10.0000',
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $triggered = false;

        DB::listen(function (QueryExecuted $query) use (&$triggered): void {
            if ($triggered) {
                return;
            }

            $sql = $query->sql;

            if (! str_contains($sql, 'from "product_variants"')
                || preg_match('/\bfor update\b/i', $sql) !== 1) {
                return;
            }

            $triggered = true;

            DB::table('raw_materials')
                ->where('id', $this->material->id)
                ->update(['is_active' => false]);
        });

        $this->postJson(
            "/api/v1/backoffice/catalog/variants/{$this->variant->id}/recipe/copy",
            [
                'source_variant_id' => $source->id,
                'expected_version' => 0,
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);

        expect($triggered)->toBeTrue()
            ->and(DB::table('variant_recipes')->where('product_variant_id', $this->variant->id)->count())->toBe(0)
            ->and(DB::table('product_variants')->where('id', $this->variant->id)->value('recipe_version'))->toBe(0);
    });
});
