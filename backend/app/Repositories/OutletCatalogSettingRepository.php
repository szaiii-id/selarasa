<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletCatalogSettingRepositoryInterface;
use App\Models\OutletCatalogSetting;

/**
 * Persistence of the per-outlet catalogue policy (one row per outlet).
 */
class OutletCatalogSettingRepository implements OutletCatalogSettingRepositoryInterface
{
    public function __construct(
        protected OutletCatalogSetting $model
    ) {}

    public function findByOutletId(int $outletId): ?OutletCatalogSetting
    {
        return $this->model->newQuery()->where('outlet_id', $outletId)->first();
    }

    public function upsertForOutlet(int $outletId, array $attributes): OutletCatalogSetting
    {
        return $this->model->newQuery()->updateOrCreate(
            ['outlet_id' => $outletId],
            $attributes,
        );
    }
}
