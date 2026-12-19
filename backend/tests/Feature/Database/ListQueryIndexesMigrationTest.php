<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('rolls back and re-applies the list query indexes migration', function () {
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_19_000001_add_list_query_indexes.php');

    expect(Schema::hasIndex('users', 'users_role_index'))->toBeTrue()
        ->and(Schema::hasIndex('stock_movements', 'stock_movements_raw_material_id_index'))->toBeTrue();

    $migration->down();

    expect(Schema::hasIndex('users', 'users_role_index'))->toBeFalse()
        ->and(Schema::hasIndex('stock_movements', 'stock_movements_raw_material_id_index'))->toBeFalse();

    $migration->up();

    expect(Schema::hasIndex('users', 'users_role_index'))->toBeTrue()
        ->and(Schema::hasIndex('stock_movements', 'stock_movements_raw_material_id_index'))->toBeTrue();
});
