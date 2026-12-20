<?php

use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->revision = VariantRecipeRevision::factory()->create([
        'change_type' => 'update',
        'reason' => 'Resep awal',
        'items_snapshot' => [
            ['raw_material_id' => 1, 'unit_id' => 1, 'net_qty' => '10.0000', 'sort_order' => 0],
        ],
    ]);
});

describe('variant_recipe_revisions schema', function () {

    it('creates a valid revision through its factory', function () {
        expect($this->revision->exists)->toBeTrue()
            ->and($this->revision->productVariant)->toBeInstanceOf(ProductVariant::class)
            ->and($this->revision->changedBy)->toBeInstanceOf(User::class)
            ->and($this->revision->items_snapshot)->toBeArray()
            ->and($this->revision->created_at)->not->toBeNull()
            ->and($this->revision->updated_at)->toBeNull();
    });

    it('enforces one row per variant and version', function () {
        expect(fn () => VariantRecipeRevision::factory()->create([
            'product_variant_id' => $this->revision->product_variant_id,
            'version' => $this->revision->version,
        ]))->toThrow(QueryException::class);
    });

    it('rejects version zero and unknown change types', function () {
        expect(fn () => VariantRecipeRevision::factory()->create(['version' => 0]))
            ->toThrow(QueryException::class)
            ->and(fn () => VariantRecipeRevision::factory()->create(['change_type' => 'bogus']))
            ->toThrow(QueryException::class);
    });
});

describe('variant recipe revision immutability', function () {

    it('rejects an UPDATE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('variant_recipe_revisions')
                    ->where('id', $this->revision->id)
                    ->update(['reason' => 'tampered']);
            });

            $this->fail('The database trigger must reject updates to variant_recipe_revisions.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        expect(DB::table('variant_recipe_revisions')->where('id', $this->revision->id)->value('reason'))
            ->toBe('Resep awal');
    });

    it('rejects a DELETE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('variant_recipe_revisions')->where('id', $this->revision->id)->delete();
            });

            $this->fail('The database trigger must reject deletes on variant_recipe_revisions.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        expect(DB::table('variant_recipe_revisions')->where('id', $this->revision->id)->exists())->toBeTrue();
    });

    it('blocks update and delete through the model', function () {
        expect(fn () => $this->revision->update(['reason' => 'tampered']))
            ->toThrow(RuntimeException::class)
            ->and(fn () => $this->revision->delete())
            ->toThrow(RuntimeException::class);
    });

    it('still allows INSERT of new revisions', function () {
        $new = VariantRecipeRevision::factory()->create([
            'product_variant_id' => $this->revision->product_variant_id,
            'version' => $this->revision->version + 1,
        ]);

        expect(DB::table('variant_recipe_revisions')->where('id', $new->id)->exists())->toBeTrue();
    });
});
