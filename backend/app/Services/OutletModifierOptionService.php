<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModifierOption;
use App\Models\OutletModifierOption;
use App\Support\OutletContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Owns the per-outlet rows of a modifier option.
 *
 * Price deltas are explicit: a row is seeded once from the option template,
 * and later template changes never touch it. Reads never coalesce back to
 * `default_price_delta`; a missing row means the option is not available.
 */
class OutletModifierOptionService
{
    public function __construct(
        protected OutletContext $outletContext
    ) {}

    /**
     * Seed the current outlet's row from the option template.
     *
     * Idempotent and non-destructive: an existing row keeps its own price.
     */
    public function seedForOption(ModifierOption $option): OutletModifierOption
    {
        return OutletModifierOption::query()->firstOrCreate(
            [
                'outlet_id' => $this->outletContext->id(),
                'modifier_option_id' => $option->id,
            ],
            [
                'price_delta' => $option->default_price_delta,
                'is_available' => true,
                'unavailable_reason' => null,
            ]
        );
    }

    /**
     * Update (or explicitly assign) the current outlet's setting.
     *
     * An available option never carries an unavailable reason. A missing row
     * is created with the submitted values: this endpoint is the explicit
     * assignment path, not a read fallback.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateForOption(ModifierOption $option, array $data): OutletModifierOption
    {
        try {
            return $this->assignForOption($option, $data);
        } catch (QueryException $exception) {
            // Two concurrent first assignments both miss the row and insert;
            // the loser hits the (outlet_id, modifier_option_id) unique index.
            if ((string) ($exception->errorInfo[0] ?? '') === '23505') {
                throw new ConflictHttpException(
                    'The outlet modifier setting was changed concurrently. Reload and try again.'
                );
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assignForOption(ModifierOption $option, array $data): OutletModifierOption
    {
        return DB::transaction(function () use ($option, $data): OutletModifierOption {
            $outletId = $this->outletContext->id();

            $setting = OutletModifierOption::query()
                ->where('outlet_id', $outletId)
                ->where('modifier_option_id', $option->id)
                ->lockForUpdate()
                ->first();

            $isAvailable = array_key_exists('is_available', $data)
                ? (bool) $data['is_available']
                : (bool) ($setting->is_available ?? true);

            $reason = $isAvailable
                ? null
                : ($data['unavailable_reason'] ?? $setting?->unavailable_reason);

            return OutletModifierOption::query()->updateOrCreate(
                [
                    'outlet_id' => $outletId,
                    'modifier_option_id' => $option->id,
                ],
                [
                    'price_delta' => $data['price_delta'],
                    'is_available' => $isAvailable,
                    'unavailable_reason' => $reason,
                ]
            )->refresh();
        });
    }
}
