<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multi-outlet v2 in-transit stock transfers (PRD-SR-MOU-002).
     */
    public function up(): void
    {
        Schema::create('outlet_transfer_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->date('business_date');
            $table->integer('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['outlet_id', 'business_date']);
        });

        DB::statement(
            'ALTER TABLE outlet_transfer_sequences ADD CONSTRAINT outlet_transfer_sequences_last_sequence_check CHECK (last_sequence >= 0)'
        );

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_number', 40)->unique();
            $table->foreignId('source_outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('destination_outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->string('discrepancy_resolution', 30)->nullable();
            $table->text('notes')->nullable();
            $table->text('discrepancy_notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('dispatched_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('dispatched_at', 6)->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('received_at', 6)->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['source_outlet_id', 'status', 'created_at']);
            $table->index(['destination_outlet_id', 'status', 'created_at']);
        });

        DB::statement(
            'ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_distinct_outlets_check CHECK (source_outlet_id <> destination_outlet_id)'
        );
        DB::statement(
            "ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_status_check CHECK (status IN ('draft', 'in_transit', 'received', 'cancelled'))"
        );
        DB::statement(
            "ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_discrepancy_resolution_check CHECK (discrepancy_resolution IS NULL OR discrepancy_resolution IN ('transit_loss', 'return_to_source'))"
        );
        DB::statement(
            'ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_version_check CHECK (version >= 1)'
        );

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('sent_qty', 18, 4);
            $table->foreignId('input_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('input_qty', 18, 4)->nullable();
            $table->decimal('received_qty', 18, 4)->nullable();
            $table->decimal('shortage_qty', 18, 4)->nullable();
            $table->decimal('unit_cost_snapshot', 18, 4)->nullable();
            $table->decimal('line_value', 18, 2)->nullable();
            $table->decimal('received_value', 18, 2)->nullable();
            $table->decimal('discrepancy_value', 18, 2)->nullable();
            $table->boolean('is_unvalued')->default(false);
            $table->string('cost_source', 30)->nullable();
            $table->string('discrepancy_reason', 40)->nullable();
            $table->foreignId('out_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('in_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('return_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestampsTz(6);

            $table->unique(['stock_transfer_id', 'raw_material_id']);
            $table->index('raw_material_id');
        });

        DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_sent_qty_check CHECK (sent_qty > 0)');
        DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_input_qty_check CHECK (input_qty IS NULL OR input_qty > 0)');
        DB::statement(
            'ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_received_qty_check CHECK (received_qty IS NULL OR (received_qty >= 0 AND received_qty <= sent_qty))'
        );
        DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_shortage_qty_check CHECK (shortage_qty IS NULL OR shortage_qty >= 0)');
        DB::statement(
            "ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_discrepancy_reason_check CHECK (discrepancy_reason IS NULL OR discrepancy_reason IN ('damaged_in_transit', 'spoilage', 'short_shipped', 'lost', 'other'))"
        );

        Schema::create('stock_transfer_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['stock_transfer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_events');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('outlet_transfer_sequences');
    }
};
