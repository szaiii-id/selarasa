<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['products', 'product_variants', 'modifier_groups', 'modifier_options'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->uuid('public_id')->nullable();
            });

            DB::statement("UPDATE {$tableName} SET public_id = gen_random_uuid() WHERE public_id IS NULL");
            DB::statement("ALTER TABLE {$tableName} ALTER COLUMN public_id SET NOT NULL");
            DB::statement("ALTER TABLE {$tableName} ALTER COLUMN public_id SET DEFAULT gen_random_uuid()");

            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->unique('public_id', $tableName.'_public_id_unique');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropUnique($tableName.'_public_id_unique');
                $table->dropColumn('public_id');
            });
        }
    }
};
