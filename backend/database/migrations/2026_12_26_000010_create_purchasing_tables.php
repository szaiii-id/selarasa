<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Purchasing foundation (PRD-SR-PUR-001 v1): suppliers, supplier items,
     * purchase orders and goods receipts.
     */
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->string('contact_person', 100)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('address')->nullable();
            $table->string('npwp', 40)->nullable();
            $table->smallInteger('payment_terms_days')->default(0);
            $table->string('bank_name', 80)->nullable();
            $table->string('bank_account_number', 60)->nullable();
            $table->string('bank_account_holder', 120)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['is_active', 'name']);
        });

        DB::statement(
            'ALTER TABLE suppliers ADD CONSTRAINT suppliers_payment_terms_days_check CHECK (payment_terms_days BETWEEN 0 AND 180)'
        );
        DB::statement('ALTER TABLE suppliers ADD CONSTRAINT suppliers_version_check CHECK (version >= 1)');

        Schema::create('supplier_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->string('supplier_sku', 60)->nullable();
            $table->foreignId('purchase_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('conversion_factor', 18, 6)->default(1);
            $table->decimal('last_unit_price', 18, 2)->default(0);
            $table->decimal('min_order_qty', 18, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz(6);

            $table->unique(['supplier_id', 'raw_material_id']);
            $table->index('raw_material_id');
        });

        DB::statement(
            'ALTER TABLE supplier_items ADD CONSTRAINT supplier_items_conversion_factor_check CHECK (conversion_factor > 0)'
        );
        DB::statement(
            'ALTER TABLE supplier_items ADD CONSTRAINT supplier_items_last_unit_price_check CHECK (last_unit_price >= 0)'
        );
        DB::statement(
            'ALTER TABLE supplier_items ADD CONSTRAINT supplier_items_min_order_qty_check CHECK (min_order_qty IS NULL OR min_order_qty > 0)'
        );

        foreach (['outlet_po_sequences', 'outlet_gr_sequences', 'outlet_supplier_invoice_sequences'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
                $table->date('business_date');
                $table->integer('last_sequence')->default(0);
                $table->timestampsTz(6);

                $table->unique(['outlet_id', 'business_date']);
            });

            DB::statement(
                "ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_last_sequence_check CHECK (last_sequence >= 0)"
            );
        }

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_number', 40)->unique();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('status', 25)->default('draft');
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->smallInteger('payment_terms_days_snapshot')->default(0);
            $table->string('tax_treatment', 30)->default('non_pkp_capitalize');
            $table->decimal('tax_percent_snapshot', 5, 2)->default(0);
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('subtotal_gross', 18, 2)->default(0);
            $table->decimal('discount_total', 18, 2)->default(0);
            $table->decimal('dpp_total', 18, 2)->default(0);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('grand_total', 18, 2)->default(0);
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->text('close_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('issued_at', 6)->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'order_date']);
            $table->index(['outlet_id', 'supplier_id', 'status']);
        });

        DB::statement(
            "ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status_check CHECK (status IN ('draft', 'issued', 'partially_received', 'received', 'short_closed', 'cancelled'))"
        );
        DB::statement(
            "ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_tax_treatment_check CHECK (tax_treatment IN ('non_pkp_capitalize', 'pkp_exclude_from_cost'))"
        );
        DB::statement(
            'ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_payment_terms_days_check CHECK (payment_terms_days_snapshot BETWEEN 0 AND 180)'
        );
        DB::statement(
            'ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_tax_percent_check CHECK (tax_percent_snapshot BETWEEN 0 AND 100)'
        );
        DB::statement(
            'ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_money_nonnegative_check CHECK (subtotal_gross >= 0 AND discount_total >= 0 AND dpp_total >= 0 AND tax_total >= 0 AND grand_total >= 0)'
        );
        DB::statement('ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_version_check CHECK (version >= 1)');

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->string('supplier_sku_snapshot', 60)->nullable();
            $table->foreignId('purchase_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('conversion_factor_snapshot', 18, 6);
            $table->decimal('ordered_input_qty', 18, 4);
            $table->decimal('ordered_base_qty', 18, 4);
            $table->decimal('received_input_qty', 18, 4)->default(0);
            $table->decimal('received_base_qty', 18, 4)->default(0);
            $table->decimal('rejected_input_qty', 18, 4)->default(0);
            $table->decimal('invoiced_input_qty', 18, 4)->default(0);
            $table->decimal('posted_inventory_cost_total', 18, 2)->default(0);
            $table->decimal('unit_price_gross', 18, 2);
            $table->decimal('line_discount_total', 18, 2)->default(0);
            $table->decimal('line_net_before_tax', 18, 2);
            $table->decimal('line_tax_amount', 18, 2)->default(0);
            $table->decimal('line_total_gross', 18, 2);
            $table->decimal('line_capitalizable_cost_total', 18, 2);
            $table->string('notes', 255)->nullable();
            $table->timestampsTz(6);

            $table->unique(['purchase_order_id', 'raw_material_id']);
            $table->index('raw_material_id');
        });

        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_conversion_factor_check CHECK (conversion_factor_snapshot > 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_ordered_input_qty_check CHECK (ordered_input_qty > 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_ordered_base_qty_check CHECK (ordered_base_qty > 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_received_input_qty_check CHECK (received_input_qty >= 0 AND received_input_qty <= ordered_input_qty)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_received_base_qty_check CHECK (received_base_qty >= 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_rejected_input_qty_check CHECK (rejected_input_qty >= 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_invoiced_input_qty_check CHECK (invoiced_input_qty >= 0 AND invoiced_input_qty <= received_input_qty)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_posted_cost_check CHECK (posted_inventory_cost_total >= 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_unit_price_check CHECK (unit_price_gross >= 0)'
        );
        DB::statement(
            'ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_line_money_check CHECK (line_discount_total >= 0 AND line_net_before_tax >= 0 AND line_tax_amount >= 0 AND line_total_gross >= 0 AND line_capitalizable_cost_total >= 0)'
        );

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('gr_number', 40)->unique();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('received_date');
            $table->string('delivery_note_number', 80)->nullable();
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at', 6)->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'received_date']);
            $table->index(['purchase_order_id', 'status']);
        });

        DB::statement(
            "ALTER TABLE goods_receipts ADD CONSTRAINT goods_receipts_status_check CHECK (status IN ('draft', 'posted', 'cancelled'))"
        );
        DB::statement('ALTER TABLE goods_receipts ADD CONSTRAINT goods_receipts_version_check CHECK (version >= 1)');

        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('purchase_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('conversion_factor_snapshot', 18, 6);
            $table->decimal('received_input_qty', 18, 4)->default(0);
            $table->decimal('received_base_qty', 18, 4)->default(0);
            $table->decimal('rejected_input_qty', 18, 4)->default(0);
            $table->string('reject_reason', 40)->nullable();
            $table->string('reject_notes', 255)->nullable();
            $table->decimal('capitalized_line_cost', 18, 2)->nullable();
            $table->decimal('unit_cost_base_snapshot', 18, 6)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestampsTz(6);

            $table->unique(['goods_receipt_id', 'purchase_order_item_id']);
            $table->index('raw_material_id');
        });

        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_conversion_factor_check CHECK (conversion_factor_snapshot > 0)'
        );
        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_received_input_qty_check CHECK (received_input_qty >= 0)'
        );
        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_received_base_qty_check CHECK (received_base_qty >= 0)'
        );
        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_rejected_input_qty_check CHECK (rejected_input_qty >= 0)'
        );
        DB::statement(
            "ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_reject_reason_check CHECK (reject_reason IS NULL OR reject_reason IN ('damaged', 'expired', 'wrong_spec', 'short_weight', 'other'))"
        );
        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_capitalized_line_cost_check CHECK (capitalized_line_cost IS NULL OR capitalized_line_cost >= 0)'
        );
        DB::statement(
            'ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_unit_cost_base_check CHECK (unit_cost_base_snapshot IS NULL OR unit_cost_base_snapshot >= 0)'
        );

        Schema::create('purchasing_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id');
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['outlet_id', 'entity_type', 'entity_id', 'created_at']);
            $table->index(['entity_type', 'entity_id']);
        });

        DB::statement(
            "ALTER TABLE purchasing_events ADD CONSTRAINT purchasing_events_entity_type_check CHECK (entity_type IN ('purchase_order', 'goods_receipt', 'supplier_invoice', 'supplier_payment'))"
        );
        DB::statement(
            "ALTER TABLE purchasing_events ADD CONSTRAINT purchasing_events_event_type_check CHECK (event_type IN ('created', 'updated', 'issued', 'posted', 'short_closed', 'cancelled', 'voided', 'payment_recorded', 'payment_voided'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('purchasing_events');
        Schema::dropIfExists('goods_receipt_items');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('outlet_supplier_invoice_sequences');
        Schema::dropIfExists('outlet_gr_sequences');
        Schema::dropIfExists('outlet_po_sequences');
        Schema::dropIfExists('supplier_items');
        Schema::dropIfExists('suppliers');
    }
};
