<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletRepositoryInterface;
use App\Models\InventorySetting;
use App\Models\Outlet;

class OutletRepository implements OutletRepositoryInterface
{
    public function __construct(
        protected Outlet $model
    ) {}

    public function default(): Outlet
    {
        return $this->model->newQuery()->firstOrCreate(
            ['code' => Outlet::DEFAULT_CODE],
            [
                'name' => 'Outlet Utama',
                'timezone' => 'Asia/Makassar',
                'is_active' => true,
            ]
        );
    }

    public function costVarianceThreshold(Outlet $outlet): string
    {
        $threshold = InventorySetting::query()
            ->where('outlet_id', $outlet->id)
            ->value('cost_variance_threshold_percent');

        return $threshold !== null
            ? (string) $threshold
            : InventorySetting::DEFAULT_COST_VARIANCE_THRESHOLD_PERCENT;
    }
}
