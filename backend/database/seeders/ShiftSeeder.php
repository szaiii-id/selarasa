<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\Shift;
use Illuminate\Database\Seeder;

class ShiftSeeder extends Seeder
{
    public function run(): void
    {
        $outletId = Outlet::query()->where('code', 'OUTLET-01')->value('id');

        if ($outletId === null) {
            $outlet = Outlet::query()->firstOrCreate(
                ['code' => 'OUTLET-01'],
                ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]
            );
            $outletId = $outlet->id;
        }

        $shifts = [
            ['name' => 'Morning Shift', 'start_time' => '08:00', 'end_time' => '16:00', 'is_active' => true],
            ['name' => 'Evening Shift', 'start_time' => '16:00', 'end_time' => '00:00', 'is_active' => true],
            ['name' => 'Night Shift', 'start_time' => '00:00', 'end_time' => '08:00', 'is_active' => true],
            ['name' => 'Weekend Special', 'start_time' => '10:00', 'end_time' => '18:00', 'is_active' => false],
        ];

        foreach ($shifts as $shiftData) {
            $exists = Shift::query()
                ->where('outlet_id', $outletId)
                ->where('name', $shiftData['name'])
                ->exists();

            if (! $exists) {
                Shift::create(array_merge($shiftData, [
                    'outlet_id' => $outletId,
                    'version' => 0,
                ]));
                $this->command->info("Shift '{$shiftData['name']}' created successfully.");
            } else {
                $this->command->warn("Shift '{$shiftData['name']}' already exists, skipping creation.");
            }
        }

        $this->command->info('Shift seeding process completed.');
    }
}
