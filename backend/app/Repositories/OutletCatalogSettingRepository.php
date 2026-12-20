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
        // A single INSERT ... ON CONFLICT DO UPDATE: two concurrent saves
        // cannot both miss and one of them fail on the outlet unique index.
        $this->model->newQuery()->upsert(
            [['outlet_id' => $outletId, ...$attributes]],
            ['outlet_id'],
            array_keys($attributes),
        );

        return $this->model->newQuery()->where('outlet_id', $outletId)->firstOrFail();
    }
}
