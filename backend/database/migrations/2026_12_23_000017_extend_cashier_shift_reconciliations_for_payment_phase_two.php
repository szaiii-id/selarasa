<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Non-cash settlement columns on the frozen Z-Report
     * (PRD-SR-PAY-002 §7). Metadata-only: the table is immutable through a
     * trigger on UPDATE/DELETE, and ADD COLUMN never touches existing rows.
     */
    public function up(): void
    {
        Schema::table('cashier_shift_reconciliations', function (Blueprint $table) {
            $table->decimal('cash_rounding_total', 18, 2)->nullable()->default(0);
            $table->decimal('non_cash_direct_sales_total', 18, 2)->nullable()->default(0);
            $table->decimal('in_shift_void_non_cash_direct_total', 18, 2)->nullable()->default(0);
            $table->jsonb('payment_method_breakdown_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shift_reconciliations', function (Blueprint $table) {
            $table->dropColumn([
                'cash_rounding_total',
                'non_cash_direct_sales_total',
                'in_shift_void_non_cash_direct_total',
                'payment_method_breakdown_snapshot',
            ]);
        });
    }
};
