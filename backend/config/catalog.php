<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Catalog Media Disk
    |--------------------------------------------------------------------------
    |
    | Filesystem disk used for product images. The public disk serves them
    | through the storage symlink; deployments can point this at S3.
    |
    */

    'media_disk' => env('CATALOG_MEDIA_DISK', 'public'),

];
