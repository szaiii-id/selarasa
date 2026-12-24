<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserOutlet>
 */
class UserOutletFactory extends Factory
{
    protected $model = UserOutlet::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'outlet_id' => Outlet::factory(),
            'is_primary' => false,
            'assigned_by' => null,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn (array $attributes) => ['is_primary' => true]);
    }
}
