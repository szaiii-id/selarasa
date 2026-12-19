<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indexes supporting the filters and sort orders used by the
     * back-office list endpoints (users, cashier shifts, inventory).
     *
     * PostgreSQL does not create indexes for foreign key columns
     * automatically, so the FK columns used as filters are added here too.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->index(['role'], 'users_role_index');
            $table->index(['is_active'], 'users_is_active_index');
            $table->index(['created_at'], 'users_created_at_index');
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            // user_id is already the leading column of cashier_shifts_user_id_status_index
            // and started_at is already the leading column of cashier_shifts_started_at_ended_at_index.
            $table->index(['status'], 'cashier_shifts_status_index');
        });

        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            // Used by the handovers eager load and by cascade deletes.
            $table->index(['cashier_shift_id'], 'cashier_shift_handovers_cashier_shift_id_index');
        });

        Schema::table('raw_material_categories', function (Blueprint $table) {
            $table->index(['created_at'], 'raw_material_categories_created_at_index');
        });

        Schema::table('raw_materials', function (Blueprint $table) {
            $table->index(['category_id'], 'raw_materials_category_id_index');
            $table->index(['is_active'], 'raw_materials_is_active_index');
            $table->index(['created_at'], 'raw_materials_created_at_index');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['raw_material_id'], 'stock_movements_raw_material_id_index');
            $table->index(['user_id'], 'stock_movements_user_id_index');
            $table->index(['movement_type'], 'stock_movements_movement_type_index');
            $table->index(['created_at'], 'stock_movements_created_at_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_movements_raw_material_id_index');
            $table->dropIndex('stock_movements_user_id_index');
            $table->dropIndex('stock_movements_movement_type_index');
            $table->dropIndex('stock_movements_created_at_index');
        });

        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropIndex('raw_materials_category_id_index');
            $table->dropIndex('raw_materials_is_active_index');
            $table->dropIndex('raw_materials_created_at_index');
        });

        Schema::table('raw_material_categories', function (Blueprint $table) {
            $table->dropIndex('raw_material_categories_created_at_index');
        });

        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->dropIndex('cashier_shift_handovers_cashier_shift_id_index');
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropIndex('cashier_shifts_status_index');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_role_index');
            $table->dropIndex('users_is_active_index');
            $table->dropIndex('users_created_at_index');
        });
    }
};
