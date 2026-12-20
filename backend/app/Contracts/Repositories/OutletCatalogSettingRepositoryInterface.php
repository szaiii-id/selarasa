<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\OutletCatalogSetting;

interface OutletCatalogSettingRepositoryInterface
{
    /**
     * Setting of one outlet, or null when it has never been saved.
     */
    public function findByOutletId(int $outletId): ?OutletCatalogSetting;

    /**
     * Create or update the single setting row of an outlet.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function upsertForOutlet(int $outletId, array $attributes): OutletCatalogSetting;
}
