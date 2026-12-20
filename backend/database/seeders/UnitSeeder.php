<?php

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    /**
     * Canonical units available out of the box.
     *
     * @var array<string, array{name: string, dimension: string}>
     */
    public const UNITS = [
        'G' => ['name' => 'Gram', 'dimension' => 'mass'],
        'KG' => ['name' => 'Kilogram', 'dimension' => 'mass'],
        'ML' => ['name' => 'Mililiter', 'dimension' => 'volume'],
        'L' => ['name' => 'Liter', 'dimension' => 'volume'],
        'PCS' => ['name' => 'Pieces', 'dimension' => 'count'],
        'KOTAK' => ['name' => 'Kotak', 'dimension' => 'packaging'],
        'KARTON' => ['name' => 'Karton', 'dimension' => 'packaging'],
        'KALENG' => ['name' => 'Kaleng', 'dimension' => 'packaging'],
    ];

    /**
     * Run the database seeds.
     *
     * firstOrCreate keeps admin edits (renamed or deactivated units) intact
     * when the seeder runs again.
     */
    public function run(): void
    {
        foreach (self::UNITS as $code => $attributes) {
            Unit::firstOrCreate(
                ['code' => $code],
                ['name' => $attributes['name'], 'dimension' => $attributes['dimension']]
            );
        }
    }
}
