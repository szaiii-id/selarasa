<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Metadata-only additions for payment phase three (PRD-SR-PAY-003 §4.3–§4.4).
     *
     * orders keeps its immutable audit trigger; order_payments stays append-only
     * with payment_status='captured' and now accepts gateway providers.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('settled_after_shift_close')->default(false);
        });

        Schema::table('order_payments', function (Blueprint $table) {
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('mdr_rate_id')->nullable()->constrained('payment_mdr_rates')->restrictOnDelete();
            $table->decimal('mdr_percent_rate_snapshot', 7, 4)->nullable();
            $table->decimal('mdr_fixed_fee_snapshot', 18, 2)->nullable();
            $table->decimal('mdr_amount', 18, 2)->nullable();
            $table->string('fee_bearer', 20)->nullable();
            $table->decimal('net_settlement_amount', 18, 2)->nullable();
        });

        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_fee_bearer_check
             CHECK (fee_bearer IS NULL OR fee_bearer IN ('merchant'))"
        );
        DB::statement(
            'CREATE UNIQUE INDEX order_payments_payment_intent_unique
             ON order_payments (payment_intent_id)
             WHERE payment_intent_id IS NOT NULL'
        );

        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_provider_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_provider_check
             CHECK (provider IN ('manual', 'sandbox', 'midtrans'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_provider_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_provider_check
             CHECK (provider IN ('manual'))"
        );
        DB::statement('DROP INDEX IF EXISTS order_payments_payment_intent_unique');
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_fee_bearer_check');

        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_intent_id');
            $table->dropConstrainedForeignId('mdr_rate_id');
            $table->dropColumn([
                'mdr_percent_rate_snapshot',
                'mdr_fixed_fee_snapshot',
                'mdr_amount',
                'fee_bearer',
                'net_settlement_amount',
            ]);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('settled_after_shift_close');
        });
    }
};
