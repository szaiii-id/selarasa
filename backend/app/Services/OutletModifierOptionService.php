<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ModifierOption;
use App\Models\OutletModifierOption;
use App\Support\OutletContext;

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
}
