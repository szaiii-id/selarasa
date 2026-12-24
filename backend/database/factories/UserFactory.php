<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutlet;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => Str::uuid()->toString(),
            'name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            // static::$password will no longer throw an error now
            'password' => static::$password ??= Hash::make('selarasa01'),
            'pin_code' => fake()->numerify('######'),
            'role' => Role::Cashier,
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Assign the created user to an outlet (opt-in, for single-outlet tests).
     */
    public function assignedTo(Outlet|int $outlet, bool $isPrimary = true): static
    {
        return $this->afterCreating(function (User $user) use ($outlet, $isPrimary) {
            $outletId = $outlet instanceof Outlet ? $outlet->id : $outlet;

            UserOutlet::query()->firstOrCreate(
                ['user_id' => $user->id, 'outlet_id' => $outletId],
                ['is_primary' => $isPrimary]
            );
        });
    }
}
