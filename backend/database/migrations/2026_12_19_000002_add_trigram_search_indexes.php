<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * GIN trigram indexes backing the ILIKE search filters on the
     * back-office list endpoints (users, raw materials, categories).
     *
     * pg_trgm is required for the gin_trgm_ops operator class. It is a
     * trusted extension on PostgreSQL 13+, so the database user only needs
     * CREATE permission on the database; on older servers the extension has
     * to be installed by a superuser beforehand. The production database
     * user therefore needs permission to create the extension (or it must
     * already be installed).
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm;');

        DB::statement('CREATE INDEX users_name_trgm_index ON users USING GIN (name gin_trgm_ops);');
        DB::statement('CREATE INDEX users_username_trgm_index ON users USING GIN (username gin_trgm_ops);');

        DB::statement('CREATE INDEX raw_materials_name_trgm_index ON raw_materials USING GIN (name gin_trgm_ops);');
        DB::statement('CREATE INDEX raw_materials_sku_trgm_index ON raw_materials USING GIN (sku gin_trgm_ops);');

        DB::statement('CREATE INDEX raw_material_categories_name_trgm_index ON raw_material_categories USING GIN (name gin_trgm_ops);');
    }

    /**
     * Reverse the migrations.
     *
     * The pg_trgm extension is intentionally left in place: it is shared by
     * every index that uses it and may have been installed by another
     * migration or by the database administrator.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_name_trgm_index;');
        DB::statement('DROP INDEX IF EXISTS users_username_trgm_index;');
        DB::statement('DROP INDEX IF EXISTS raw_materials_name_trgm_index;');
        DB::statement('DROP INDEX IF EXISTS raw_materials_sku_trgm_index;');
        DB::statement('DROP INDEX IF EXISTS raw_material_categories_name_trgm_index;');
    }
};
