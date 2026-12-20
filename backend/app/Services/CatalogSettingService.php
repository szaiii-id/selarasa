<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletCatalogSettingRepositoryInterface;
use App\Models\OutletCatalogSetting;
use App\Models\User;
use App\Support\BcMath;
use App\Support\OutletContext;

/**
 * Per-outlet catalogue policy. Reads never create the row: an outlet without
 * a saved setting answers the 35 percent default, exactly like the cost engine.
 */
final class CatalogSettingService
{
    public function __construct(
        private readonly OutletCatalogSettingRepositoryInterface $repository,
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @return array{outlet_id: int, target_food_cost_percent: string, updated_by: ?string, updated_at: ?string}
     */
    public function current(): array
    {
        return $this->present($this->repository->findByOutletId($this->outletContext->id()));
    }

    /**
     * @return array{outlet_id: int, target_food_cost_percent: string, updated_by: ?string, updated_at: ?string}
     */
    public function update(string $targetFoodCostPercent, User $user): array
    {
        $setting = $this->repository->upsertForOutlet($this->outletContext->id(), [
            'target_food_cost_percent' => BcMath::round($targetFoodCostPercent, BcMath::MONEY_SCALE),
            'updated_by' => $user->id,
        ]);

        return $this->present($setting);
    }

    /**
     * @return array{outlet_id: int, target_food_cost_percent: string, updated_by: ?string, updated_at: ?string}
     */
    private function present(?OutletCatalogSetting $setting): array
    {
        return [
            'outlet_id' => $this->outletContext->id(),
            'target_food_cost_percent' => $setting !== null
                ? BcMath::round((string) $setting->target_food_cost_percent, BcMath::MONEY_SCALE)
                : OutletCatalogSetting::DEFAULT_TARGET_FOOD_COST_PERCENT,
            'updated_by' => $setting?->updated_by,
            'updated_at' => $setting?->updated_at?->toIso8601String(),
        ];
    }
}
