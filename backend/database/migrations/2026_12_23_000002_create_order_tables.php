<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Order engine schema (PRD-SR-ORD-001 v1.1).
     *
     * Every order row snapshots the prices, names, channel configuration and
     * HPP at sale time, so later catalog edits never rewrite history.
     */
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            return;
        }

        Schema::create('outlet_order_sequences', function (Blueprint $table) {
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->date('business_date');
            $table->unsignedBigInteger('last_value')->default(0);
            $table->timestamps();

            $table->primary(['outlet_id', 'business_date']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('cashier_shift_id')->constrained('cashier_shifts')->restrictOnDelete();
            $table->foreignUuid('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->string('order_number', 64)->unique();
            $table->string('status', 20)->default('completed');
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->boolean('is_grace_period_order')->default(false);
            $table->boolean('has_stock_warning')->default(false);

            // Channel snapshot
            $table->string('channel_code_snapshot', 40);
            $table->string('channel_name_snapshot', 100);
            $table->string('channel_type_snapshot', 20);
            $table->decimal('commission_percent_snapshot', 5, 2)->default(0);
            $table->decimal('tax_rate_percent_snapshot', 5, 2)->default(0);
            $table->decimal('service_charge_rate_percent_snapshot', 5, 2)->default(0);
            $table->boolean('tax_inclusive_snapshot')->default(false);
            $table->boolean('service_charge_taxable_snapshot')->default(false);

            // Money snapshot
            $table->decimal('subtotal_amount', 18, 2);
            $table->decimal('service_charge_amount', 18, 2)->default(0);
            $table->decimal('item_tax_amount', 18, 2)->default(0);
            $table->decimal('service_charge_tax_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('rounding_amount', 18, 2)->default(0);
            $table->decimal('grand_total', 18, 2);
            $table->decimal('commission_amount', 18, 2)->default(0);
            $table->decimal('net_proceeds', 18, 2)->default(0);
            $table->decimal('merchant_payout_estimate', 18, 2)->default(0);

            // Cost snapshot (ADR 0004)
            $table->decimal('total_hpp_snapshot', 18, 2)->nullable();
            $table->string('hpp_status', 24);

            $table->text('customer_note')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamp('completed_at');
            $table->timestamps();

            $table->index(['outlet_id', 'completed_at']);
            $table->index(['cashier_shift_id', 'completed_at']);
            $table->index('status');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();

            $table->string('product_name_snapshot', 100);
            $table->string('variant_name_snapshot', 100);
            $table->string('sku_snapshot', 50);
            $table->boolean('is_taxable_snapshot');
            $table->boolean('is_service_chargeable_snapshot');

            $table->decimal('unit_base_price', 18, 2);
            $table->decimal('unit_modifiers_total', 18, 2)->default(0);
            $table->decimal('unit_price', 18, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('line_subtotal', 18, 2);

            $table->decimal('unit_hpp_snapshot', 18, 2)->nullable();
            $table->decimal('line_hpp_snapshot', 18, 2)->nullable();
            $table->string('hpp_status', 24);

            $table->string('notes', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_id');
        });

        Schema::create('order_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->restrictOnDelete();
            $table->foreignId('modifier_option_id')->constrained('modifier_options')->restrictOnDelete();
            $table->string('group_name_snapshot', 100);
            $table->string('option_name_snapshot', 100);
            $table->decimal('price_delta_snapshot', 18, 2)->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_item_id');
        });

        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('payment_method', 30);
            $table->decimal('amount', 18, 2);
            $table->decimal('cash_received', 18, 2)->nullable();
            $table->decimal('change_amount', 18, 2)->default(0);
            $table->string('external_reference', 64)->nullable();
            $table->timestamp('paid_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_id');
        });

        DB::statement(
            'ALTER TABLE outlet_order_sequences ADD CONSTRAINT outlet_order_sequences_last_value_check CHECK (last_value >= 0)'
        );
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('completed','voided'))"
        );
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_version_check CHECK (version >= 0)');
        DB::statement(
            'CREATE UNIQUE INDEX orders_cashier_shift_grace_unique ON orders (cashier_shift_id) WHERE is_grace_period_order = true'
        );
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_check CHECK (quantity > 0)');
        DB::statement(
            'ALTER TABLE order_item_modifiers ADD CONSTRAINT order_item_modifiers_price_delta_check CHECK (price_delta_snapshot >= 0)'
        );
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_method_check CHECK (payment_method IN ('cash','external_aggregator'))"
        );
        DB::statement('ALTER TABLE order_payments ADD CONSTRAINT order_payments_amount_check CHECK (amount >= 0)');
        DB::statement('ALTER TABLE order_payments ADD CONSTRAINT order_payments_change_check CHECK (change_amount >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payments');
        Schema::dropIfExists('order_item_modifiers');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('outlet_order_sequences');
    }
};
