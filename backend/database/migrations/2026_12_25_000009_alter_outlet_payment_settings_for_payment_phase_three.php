<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gateway configuration per outlet (PRD-SR-PAY-003 §4.5).
     */
    public function up(): void
    {
        Schema::table('outlet_payment_settings', function (Blueprint $table) {
            $table->boolean('gateway_enabled')->default(false);
            $table->string('gateway_provider', 30)->nullable();
            $table->string('credential_profile_key', 64)->nullable();
            $table->string('qris_mode', 24)->default('manual_static');
            $table->integer('qris_expiry_seconds')->default(300);
        });

        DB::statement(
            "ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_gateway_provider_check
             CHECK (gateway_provider IS NULL OR gateway_provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            "ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_qris_mode_check
             CHECK (qris_mode IN ('manual_static', 'dynamic_gateway', 'both'))"
        );
        DB::statement(
            'ALTER TABLE outlet_payment_settings ADD CONSTRAINT outlet_payment_settings_qris_expiry_check
             CHECK (qris_expiry_seconds BETWEEN 60 AND 1800)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE outlet_payment_settings DROP CONSTRAINT IF EXISTS outlet_payment_settings_qris_expiry_check');
        DB::statement('ALTER TABLE outlet_payment_settings DROP CONSTRAINT IF EXISTS outlet_payment_settings_qris_mode_check');
        DB::statement('ALTER TABLE outlet_payment_settings DROP CONSTRAINT IF EXISTS outlet_payment_settings_gateway_provider_check');

        Schema::table('outlet_payment_settings', function (Blueprint $table) {
            $table->dropColumn([
                'gateway_enabled',
                'gateway_provider',
                'credential_profile_key',
                'qris_mode',
                'qris_expiry_seconds',
            ]);
        });
    }
};
