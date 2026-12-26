<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutlet;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Demo accounts carry well-known credentials (selarasa01 / PIN
        // 123456): never create them outside local/testing, even when a
        // seeder is run by hand or RUN_SEEDERS is misconfigured.
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        // Daftar akun yang akan disemai (1 akun per role)
        $users = [
            [
                'name' => 'Super Admin SelaRasa',
                'username' => Role::Admin->value,
                'role' => Role::Admin,
            ],
            [
                'name' => 'Manager SelaRasa',
                'username' => Role::Manager->value,
                'role' => Role::Manager,
            ],
            [
                'name' => 'Staf Inventory',
                'username' => Role::Inventory->value,
                'role' => Role::Inventory,
            ],
            [
                'name' => 'Cashier SelaRasa',
                'username' => Role::Cashier->value,
                'role' => Role::Cashier,
            ],
            [
                'name' => 'Kitchen SelaRasa',
                'username' => Role::Kitchen->value,
                'role' => Role::Kitchen,
            ],
        ];

        foreach ($users as $userData) {
            $roleExists = User::where('role', $userData['role'])->exists();

            if (! $roleExists) {
                $user = User::create([
                    'name' => $userData['name'],
                    'username' => $userData['username'],
                    'password' => Hash::make('selarasa01'),
                    'pin_code' => Hash::make('123456'),
                    'role' => $userData['role'],
                    'is_active' => true,
                ]);

                if ($userData['role'] !== Role::Admin) {
                    $outletId = Outlet::query()->where('code', 'OUTLET-01')->value('id');

                    if ($outletId !== null) {
                        UserOutlet::query()->firstOrCreate(
                            ['user_id' => $user->id, 'outlet_id' => $outletId],
                            ['is_primary' => true]
                        );
                    }
                }

                $this->command->info("Account with role '{$userData['role']->value}' created successfully.");
            } else {
                $this->command->warn("Account with role '{$userData['role']->value}' already exists, skipping creation.");
            }
        }

        $this->command->info('User seeding process completed.');
    }
}
