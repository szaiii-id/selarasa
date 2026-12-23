<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Open bills (draft-to-order, PRD-SR-OBL-001).
     *
     * Channel rates are frozen at open time; a settled bill points to the
     * immutable order it produced.
     */
    public function up(): void
    {
        Schema::create('open_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();

            $table->string('channel_code_snapshot', 32);
            $table->string('channel_name_snapshot', 64);
            $table->string('channel_type_snapshot', 20);
            $table->decimal('tax_percent_snapshot', 5, 2)->default(0);
            $table->decimal('service_charge_percent_snapshot', 5, 2)->default(0);
            $table->decimal('commission_percent_snapshot', 5, 2)->default(0);
            $table->boolean('tax_inclusive_snapshot')->default(false);
            $table->boolean('service_charge_taxable_snapshot')->default(false);

            $table->string('bill_number', 64)->unique();
            $table->string('guest_label', 64)->nullable();
            $table->string('status', 20)->default('open');
            $table->integer('current_round_no')->default(0);
            $table->timestamp('bill_printed_at', 6)->nullable();
            $table->integer('proforma_print_count')->default(0);
            $table->boolean('proforma_needs_reprint')->default(false);

            $table->foreignUuid('opened_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by_shift_id')->constrained('cashier_shifts')->restrictOnDelete();

            $table->foreignId('settled_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignUuid('settled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('settled_at', 6)->nullable();

            $table->foreignId('merged_into_bill_id')->nullable()->constrained('open_bills')->restrictOnDelete();

            $table->foreignUuid('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('cancelled_approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancelled_reason', 255)->nullable();
            $table->timestamp('cancelled_at', 6)->nullable();

            $table->integer('version')->default(0);
            $table->timestamp('opened_at', 6);
            $table->timestamps();

            $table->index(['outlet_id', 'status', 'opened_at']);
        });

        DB::statement(
            "ALTER TABLE open_bills ADD CONSTRAINT open_bills_status_check
             CHECK (status IN ('open', 'settled', 'cancelled', 'merged'))"
        );
        DB::statement('ALTER TABLE open_bills ADD CONSTRAINT open_bills_version_check CHECK (version >= 0)');
        DB::statement('ALTER TABLE open_bills ADD CONSTRAINT open_bills_round_check CHECK (current_round_no >= 0)');
        DB::statement('ALTER TABLE open_bills ADD CONSTRAINT open_bills_proforma_count_check CHECK (proforma_print_count >= 0)');
        DB::statement(
            "ALTER TABLE open_bills ADD CONSTRAINT open_bills_terminal_state_check CHECK (
                (status = 'open' AND settled_order_id IS NULL AND merged_into_bill_id IS NULL AND cancelled_at IS NULL)
                OR (status = 'settled' AND settled_order_id IS NOT NULL AND settled_at IS NOT NULL)
                OR (status = 'merged' AND merged_into_bill_id IS NOT NULL)
                OR (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancelled_reason IS NOT NULL)
            )"
        );

        // One live bill per table; holds (NULL table) are exempt.
        DB::statement(
            "CREATE UNIQUE INDEX open_bills_dining_table_open_unique
             ON open_bills (dining_table_id)
             WHERE status = 'open' AND dining_table_id IS NOT NULL"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('open_bills');
    }
};
