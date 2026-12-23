<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\Outlet;
use Illuminate\Database\Seeder;

/**
 * Deterministic demo dining areas and tables (local/testing).
 *
 * Idempotent: areas are matched by (outlet, name) and tables by
 * (outlet, code) so reruns never duplicate the floor plan.
 */
class DiningSeeder extends Seeder
{
    /**
     * @var array<string, list<string>>
     */
    private const FLOOR_PLAN = [
        'Indoor' => ['A01', 'A02', 'A03', 'A04', 'A05', 'A06'],
        'Outdoor' => ['B01', 'B02', 'B03', 'B04'],
        'VIP' => ['V01', 'V02'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('DiningSeeder is only for local/testing; skipping.');

            return;
        }

        $outlet = Outlet::query()->where('code', config('outlet.default_code'))->firstOrFail();

        $areaSort = 0;

        foreach (self::FLOOR_PLAN as $areaName => $tableCodes) {
            $area = DiningArea::query()->firstOrCreate(
                ['outlet_id' => $outlet->id, 'name' => $areaName],
                ['sort_order' => $areaSort, 'is_active' => true, 'version' => 0],
            );

            foreach ($tableCodes as $index => $code) {
                DiningTable::query()->firstOrCreate(
                    ['outlet_id' => $outlet->id, 'code' => $code],
                    [
                        'dining_area_id' => $area->id,
                        'name' => 'Meja '.$code,
                        'capacity' => 4,
                        'sort_order' => $index,
                        'is_active' => true,
                        'version' => 0,
                    ],
                );
            }

            $areaSort++;
        }
    }
}
