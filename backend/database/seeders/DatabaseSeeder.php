<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            ShiftSeeder::class,
            CashierShiftSeeder::class,
            UnitSeeder::class,
            InventorySeeder::class,
        ]);

        /**
         * Deterministic demo catalog (menu, modifiers, channels) for the POS
         * and the E2E golden journey. Never runs outside local/testing.
         */
        if (app()->environment(['local', 'testing'])) {
            $this->call(DiningSeeder::class);
            $this->call(DemoCatalogSeeder::class);
            $this->call(DemoOrderSeeder::class);
        }

        /**
         * K6 load testing dummy accounts are only needed in the
         * dedicated testing environment, never in local/production.
         */
        if (app()->environment('testing')) {
            $this->call([
                K6LoadTestSeeder::class,
            ]);
        }
    }
}
