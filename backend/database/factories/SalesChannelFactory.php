<?php

namespace Database\Factories;

use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesChannel>
 */
class SalesChannelFactory extends Factory
{
    protected $model = SalesChannel::class;

    public function definition(): array
    {
        return [
            'code' => strtolower(implode('_', $this->faker->unique()->words(2))),
            'name' => ucfirst($this->faker->unique()->words(2, true)),
            'channel_type' => SalesChannel::TYPE_DIRECT,
            'is_default' => false,
            'sort_order' => 0,
            'is_active' => true,
            'version' => 0,
        ];
    }

    /**
     * Marks the channel as the live default (unique partial index). Only
     * usable while no other default exists.
     */
    public function default(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_default' => true,
        ]);
    }

    public function aggregator(): static
    {
        return $this->state(fn (array $attributes) => [
            'channel_type' => SalesChannel::TYPE_AGGREGATOR,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
