<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gateway-ready payment columns (PRD-SR-PAY-002 §7).
     *
     * order_payments is immutable (trigger on UPDATE/DELETE), so every change
     * here is metadata-only: ADD COLUMN with a default/NULL and constraint
     * swaps. No row is ever updated.
     */
    public function up(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->string('provider', 32)->default('manual');
            $table->string('payment_status', 24)->default('captured');
            $table->string('reference_number', 64)->nullable();
            $table->string('external_payment_id', 128)->nullable()->unique();
            $table->string('card_last4', 4)->nullable();
            $table->string('issuer_label', 32)->nullable();
            $table->foreignUuid('recorded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();

            $table->index(['payment_method', 'order_id']);
        });

        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_provider_check
             CHECK (provider IN ('manual'))"
        );
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_status_check
             CHECK (payment_status IN ('captured'))"
        );
        DB::statement(
            'ALTER TABLE order_payments ADD CONSTRAINT order_payments_card_last4_check
             CHECK (card_last4 IS NULL OR card_last4 ~ \'^[0-9]{4}$\')'
        );

        // Widen the method whitelist. Existing rows ('cash',
        // 'external_aggregator') all satisfy the new list.
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_method_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_method_check
             CHECK (payment_method IN ('cash','qris','edc_debit','edc_credit','bank_transfer','external_aggregator'))"
        );

        // Only tighten the amount check after proving no legacy zero row
        // exists; otherwise keep the old constraint and let the service
        // reject non-positive amounts.
        if (DB::table('order_payments')->where('amount', 0)->doesntExist()) {
            DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_amount_check');
            DB::statement('ALTER TABLE order_payments ADD CONSTRAINT order_payments_amount_check CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_amount_check');
        DB::statement('ALTER TABLE order_payments ADD CONSTRAINT order_payments_amount_check CHECK (amount >= 0)');
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_method_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_method_check
             CHECK (payment_method IN ('cash','external_aggregator'))"
        );

        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropUnique(['external_payment_id']);
            $table->dropIndex(['payment_method', 'order_id']);
            $table->dropConstrainedForeignId('recorded_by_user_id');
            $table->dropColumn(['provider', 'payment_status', 'reference_number', 'external_payment_id', 'card_last4', 'issuer_label']);
        });
    }
};
