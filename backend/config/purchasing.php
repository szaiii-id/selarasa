<?php

return [
    /*
    | Default PPN percentage used when a Purchase Order does not send an
    | explicit tax_percent_snapshot. Kept configurable so non-PKP outlets
    | can stay at 0 while PKP outlets configure their effective rate.
    */
    'default_tax_percent' => env('PURCHASING_DEFAULT_TAX_PERCENT', '0'),

    'default_tax_treatment' => env('PURCHASING_DEFAULT_TAX_TREATMENT', 'non_pkp_capitalize'),
];
