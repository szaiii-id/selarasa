<?php

declare(strict_types=1);

use App\Models\Outlet;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Outlet
    |--------------------------------------------------------------------------
    |
    | Code of the outlet the application operates on until per-user outlet
    | selection exists. Resolved by CurrentOutletResolver / OutletContext;
    | never fall back to the first outlet row.
    |
    */

    'default_code' => env('OUTLET_DEFAULT_CODE', Outlet::DEFAULT_CODE),

];
