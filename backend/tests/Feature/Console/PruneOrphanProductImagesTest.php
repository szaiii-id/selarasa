<?php

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');

    Storage::disk('public')->put('products/active.jpg', 'active');
    Storage::disk('public')->put('products/soft-deleted.jpg', 'deleted');
    Storage::disk('public')->put('products/orphan.jpg', 'orphan');
    Storage::disk('public')->put('products/nested/orphan-2.jpg', 'orphan');
    Storage::disk('public')->put('logos/outlet-logo.png', 'logo');

    Product::factory()->create(['image_path' => 'products/active.jpg']);

    $softDeleted = Product::factory()->create(['image_path' => 'products/soft-deleted.jpg']);
    $softDeleted->delete();
});

describe('catalog:prune-orphan-images', function () {
    it('reports orphan files without deleting them in dry-run mode', function () {
        $this->artisan('catalog:prune-orphan-images', ['--dry-run' => true])
            ->expectsOutputToContain('[dry-run] Would delete: products/orphan.jpg')
            ->expectsOutputToContain('[dry-run] Would delete: products/nested/orphan-2.jpg')
            ->expectsOutputToContain('Found 2 orphan product image(s) (dry run, nothing deleted).')
            ->assertSuccessful();

        expect(Storage::disk('public')->exists('products/orphan.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('products/nested/orphan-2.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('products/active.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('products/soft-deleted.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('logos/outlet-logo.png'))->toBeTrue();
    });

    it('deletes only unreferenced files under products', function () {
        $this->artisan('catalog:prune-orphan-images')
            ->expectsOutputToContain('Deleted: products/orphan.jpg')
            ->expectsOutputToContain('Deleted: products/nested/orphan-2.jpg')
            ->expectsOutputToContain('Deleted 2 orphan product image(s).')
            ->assertSuccessful();

        expect(Storage::disk('public')->exists('products/orphan.jpg'))->toBeFalse()
            ->and(Storage::disk('public')->exists('products/nested/orphan-2.jpg'))->toBeFalse()
            ->and(Storage::disk('public')->exists('products/active.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('products/soft-deleted.jpg'))->toBeTrue()
            ->and(Storage::disk('public')->exists('logos/outlet-logo.png'))->toBeTrue();
    });

    it('is a no-op when there are no orphan files', function () {
        Storage::disk('public')->delete([
            'products/orphan.jpg',
            'products/nested/orphan-2.jpg',
        ]);

        $this->artisan('catalog:prune-orphan-images')
            ->expectsOutputToContain('No orphan product images found.')
            ->assertSuccessful();
    });
});
