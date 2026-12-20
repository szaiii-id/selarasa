<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'category_id' => ProductCategory::factory(),
            'name' => ucfirst($this->faker->unique()->words(2, true)),
            'sku' => Str::upper($this->faker->unique()->bothify('PRD-####??')),
            'stock_mode' => $this->faker->randomElement(Product::STOCK_MODES),
            'is_taxable' => true,
            'is_service_chargeable' => true,
            'is_active' => true,
            'sort_order' => 0,
            'description' => null,
            'image_path' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    public function inCategory(ProductCategory $category): static
    {
        return $this->state(fn (array $attributes) => ['category_id' => $category->id]);
    }
}
