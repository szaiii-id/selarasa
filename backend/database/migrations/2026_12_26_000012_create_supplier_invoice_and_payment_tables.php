<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Supplier invoices, 3-way match lines, supplier payments and AP aging
     * support (PRD-SR-PUR-001 v1).
     */
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 80);
            $table->string('normalized_invoice_number', 80);
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->string('status', 20)->default('unpaid');
            $table->date('invoice_date');
            $table->date('due_date');
            $table->smallInteger('payment_terms_days_snapshot')->default(0);
            $table->string('tax_treatment', 30)->default('non_pkp_capitalize');
            $table->decimal('tax_percent_snapshot', 5, 2)->default(0);
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('subtotal_gross', 18, 2)->default(0);
            $table->decimal('discount_total', 18, 2)->default(0);
            $table->decimal('dpp_total', 18, 2)->default(0);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('grand_total', 18, 2)->default(0);
            $table->decimal('price_variance_total', 18, 2)->default(0);
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->text('variance_reason')->nullable();
            $table->text('void_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('voided_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'due_date']);
            $table->index(['outlet_id', 'supplier_id', 'status']);
            $table->index(['purchase_order_id', 'status']);
        });

        DB::statement(
            "CREATE UNIQUE INDEX supplier_invoices_supplier_active_number_unique
             ON supplier_invoices (supplier_id, normalized_invoice_number)
             WHERE status <> 'voided'"
        );
        DB::statement(
            "ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_status_check CHECK (status IN ('unpaid', 'partially_paid', 'paid', 'voided'))"
        );
        DB::statement(
            "ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_tax_treatment_check CHECK (tax_treatment IN ('non_pkp_capitalize', 'pkp_exclude_from_cost'))"
        );
        DB::statement(
            'ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_payment_terms_check CHECK (payment_terms_days_snapshot BETWEEN 0 AND 180)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_tax_percent_check CHECK (tax_percent_snapshot BETWEEN 0 AND 100)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_money_check CHECK (subtotal_gross >= 0 AND discount_total >= 0 AND dpp_total >= 0 AND tax_total >= 0 AND grand_total >= 0)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_paid_amount_check CHECK (paid_amount >= 0 AND paid_amount <= grand_total)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_number_not_blank_check CHECK (length(btrim(invoice_number)) > 0 AND length(btrim(normalized_invoice_number)) > 0)'
        );
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_version_check CHECK (version >= 1)');

        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->decimal('billed_input_qty', 18, 4);
            $table->decimal('po_unit_price_gross_snapshot', 18, 2);
            $table->decimal('billed_unit_price_gross', 18, 2);
            $table->decimal('line_discount_total', 18, 2)->default(0);
            $table->decimal('line_net_before_tax', 18, 2);
            $table->decimal('line_tax_amount', 18, 2);
            $table->decimal('line_total_gross', 18, 2);
            $table->decimal('line_capitalizable_cost_total', 18, 2);
            $table->decimal('price_variance', 18, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestampsTz(6);

            $table->unique(['supplier_invoice_id', 'purchase_order_item_id']);
            $table->index('raw_material_id');
            $table->index('purchase_order_item_id');
        });

        DB::statement(
            'ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_billed_qty_check CHECK (billed_input_qty > 0)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_price_check CHECK (po_unit_price_gross_snapshot >= 0 AND billed_unit_price_gross >= 0 AND line_discount_total >= 0)'
        );
        DB::statement(
            'ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_amounts_check CHECK (line_net_before_tax >= 0 AND line_tax_amount >= 0 AND line_total_gross >= 0 AND line_capitalizable_cost_total >= 0)'
        );

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('payment_method', 30);
            $table->date('payment_date');
            $table->string('reference_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('posted');
            $table->string('idempotency_key', 100)->unique();
            $table->string('request_fingerprint', 64);
            $table->text('void_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('voided_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'payment_date']);
            $table->index(['supplier_invoice_id', 'status']);
            $table->index(['supplier_id', 'status']);
        });

        DB::statement(
            "ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_status_check CHECK (status IN ('posted', 'voided'))"
        );
        DB::statement(
            "ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_method_check CHECK (payment_method IN ('cash', 'bank_transfer', 'transfer', 'giro', 'cheque', 'other'))"
        );
        DB::statement('ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_amount_check CHECK (amount > 0)');
        DB::statement(
            'ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_idempotency_key_not_blank_check CHECK (length(btrim(idempotency_key)) > 0)'
        );
        DB::statement('ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_version_check CHECK (version >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoices');
    }
};
