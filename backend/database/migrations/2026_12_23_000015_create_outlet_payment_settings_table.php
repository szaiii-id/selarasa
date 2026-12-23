<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payment behaviour per outlet (PRD-SR-PAY-002 §7).
     *
     * Mirrors outlet_reconciliation_settings: one row per outlet, an
     * optimistic version and updated_by. `cash` is always enabled.
     */
    public function up(): void
    {
        Schema::create('outlet_payment_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->string('cash_rounding_mode', 24)->default('none');
            $table->jsonb('enabled_payment_methods')->default(
                '["cash","qris","edc_debit","edc_credit","bank_transfer"]'
            );
            $table->boolean('require_reference_for_edc')->default(false);
            $table->boolean('require_reference_for_transfer')->default(false);
            $table->integer('max_split_payments')->default(4);
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_rounding_mode_check
             CHECK (cash_rounding_mode IN ('none', 'nearest_100', 'nearest_500', 'down_100', 'down_500'))"
        );
        DB::statement(
            "ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_methods_array_check
             CHECK (jsonb_typeof(enabled_payment_methods) = 'array')"
        );
        DB::statement(
            'ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_max_split_check
             CHECK (max_split_payments BETWEEN 1 AND 10)'
        );
        DB::statement(
            'ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_version_check
             CHECK (version >= 0)'
        );

        $outletIds = DB::table('outlets')->pluck('id');

        foreach ($outletIds as $outletId) {
            DB::table('outlet_payment_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'cash_rounding_mode' => 'none',
                    'enabled_payment_methods' => '["cash","qris","edc_debit","edc_credit","bank_transfer"]',
                    'require_reference_for_edc' => false,
                    'require_reference_for_transfer' => false,
                    'max_split_payments' => 4,
                    'version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_payment_settings');
    }
};
