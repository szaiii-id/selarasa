<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\StockMovementRequest;
use App\Models\User;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\Factories\Factory;

class StockMovementRequestFactory extends Factory
{
    protected $model = StockMovementRequest::class;

    public function definition(): array
    {
        $payload = [
            'raw_material_id' => 1,
            'movement_type' => 'PURCHASE_IN',
            'quantity' => null,
            'input_qty' => '10',
            'input_unit_id' => null,
            'cost_input_mode' => 'total',
            'gross_total_cost' => '300000',
            'unit_cost' => null,
            'discount_amount' => null,
            'allocated_extra_cost' => null,
            'reason' => 'Pembelian harga melonjak',
            'reference_id' => 'REF-'.$this->faker->bothify('????-#####'),
        ];

        return [
            'outlet_id' => Outlet::factory(),
            'raw_material_id' => RawMaterial::factory(),
            'requested_by' => User::factory(),
            'movement_type' => $payload['movement_type'],
            'payload' => $payload,
            'request_fingerprint' => fn (array $attributes) => RequestFingerprint::make($attributes['payload']),
            'status' => StockMovementRequest::STATUS_PENDING,
            'variance_percent' => '100.00',
            'unit_cost_snapshot' => '30000',
            'wac_before' => '15000',
            'idempotency_key' => null,
        ];
    }

    /**
     * Point the request (and its payload) at one material.
     */
    public function forMaterial(RawMaterial $material): static
    {
        return $this->state(function (array $attributes) use ($material) {
            $payload = $attributes['payload'];
            $payload['raw_material_id'] = $material->id;

            return [
                'raw_material_id' => $material->id,
                'payload' => $payload,
                'request_fingerprint' => RequestFingerprint::make($payload),
            ];
        });
    }
}
