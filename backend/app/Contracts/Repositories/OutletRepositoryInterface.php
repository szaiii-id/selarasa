<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\InventorySetting;
use App\Models\Outlet;

interface OutletRepositoryInterface
{
    public function findById(int $id): ?Outlet;

    public function findByIdForShare(int $id): ?Outlet;

    /**
     * The outlet inventory is currently operated from (defaults to OUTLET-01).
     */
    public function default(): Outlet;

    /**
     * Configured cost variance threshold for anomaly detection, in percent.
     */
    public function costVarianceThreshold(Outlet $outlet): string;

    /**
     * Inventory settings of an outlet, created with defaults when missing.
     */
    public function settings(Outlet $outlet): InventorySetting;

    /**
     * Update the inventory settings of an outlet.
     */
    public function updateSettings(Outlet $outlet, array $attributes): InventorySetting;
}
