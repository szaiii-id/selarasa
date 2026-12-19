<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Outlet;

interface OutletRepositoryInterface
{
    /**
     * The outlet inventory is currently operated from (defaults to OUTLET-01).
     */
    public function default(): Outlet;

    /**
     * Configured cost variance threshold for anomaly detection, in percent.
     */
    public function costVarianceThreshold(Outlet $outlet): string;
}
