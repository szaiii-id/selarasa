<?php

namespace Database\Factories;

use App\Models\DiningTable;
use App\Models\OpenBillGroup;
use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenBillGroup>
 */
class OpenBillGroupFactory extends Factory
{
    protected $model = OpenBillGroup::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'dining_table_id' => null,
            'closed_at' => null,
            'version' => 0,
        ];
    }

    public function forTable(DiningTable $table): static
    {
        return $this->state(fn (): array => [
            'outlet_id' => $table->outlet_id,
            'dining_table_id' => $table->id,
        ]);
    }
}
