<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ProductVariantConflictException;
use App\Models\OutletProductVariant;
use App\Models\ProductVariant;
use App\Support\OutletContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Owns the per-outlet rows of a variant.
 *
 * Prices are explicit: a row is seeded once from the variant template, and
 * later template changes never touch it. Reads never coalesce back to
 * `default_price`; a missing row is simply unassigned.
 */
class OutletProductVariantService
{
    public function __construct(
        protected OutletContext $outletContext
    ) {}

    /**
     * Seed the current outlet's row from the variant template.
     *
     * Idempotent and non-destructive: an existing row keeps its own price.
     */
    public function seedForVariant(ProductVariant $variant): OutletProductVariant
    {
        return OutletProductVariant::query()->firstOrCreate(
            [
                'outlet_id' => $this->outletContext->id(),
                'product_variant_id' => $variant->id,
            ],
            [
                'price' => $variant->default_price,
                'is_available' => true,
                'unavailable_reason' => null,
            ]
        );
    }

    /**
     * Update (or explicitly assign) the current outlet's settings.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateForVariant(ProductVariant $variant, array $data): OutletProductVariant
    {
        try {
            return $this->assignForVariant($variant, $data);
        } catch (QueryException $exception) {
            // Two concurrent first assignments both miss the row and insert;
            // the loser hits the (outlet_id, product_variant_id) unique index.
            if ((string) ($exception->errorInfo[0] ?? '') === '23505') {
                throw ProductVariantConflictException::concurrentOutletSettingChange();
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assignForVariant(ProductVariant $variant, array $data): OutletProductVariant
    {
        return DB::transaction(function () use ($variant, $data): OutletProductVariant {
            $outletId = $this->outletContext->id();

            $setting = OutletProductVariant::query()
                ->where('outlet_id', $outletId)
                ->where('product_variant_id', $variant->id)
                ->lockForUpdate()
                ->first();

            $isAvailable = array_key_exists('is_available', $data)
                ? (bool) $data['is_available']
                : (bool) ($setting->is_available ?? true);

            // An available item cannot carry a reason for being unavailable.
            $reason = $isAvailable
                ? null
                : ($data['unavailable_reason'] ?? $setting?->unavailable_reason);

            return OutletProductVariant::query()->updateOrCreate(
                [
                    'outlet_id' => $outletId,
                    'product_variant_id' => $variant->id,
                ],
                [
                    'price' => $data['price'],
                    'is_available' => $isAvailable,
                    'unavailable_reason' => $reason,
                ]
            )->refresh();
        });
    }
}
