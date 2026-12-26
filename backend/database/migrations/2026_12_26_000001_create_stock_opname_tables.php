<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock opname sessions (PRD-SR-REP-002 v1.1).
     *
     * Header + counted lines + append-only audit events + active locks that
     * stop two sessions from counting the same material at the same outlet.
     * Actuators are UUIDs (users.id); entity identifiers stay BIGINT.
     */
    public function up(): void
    {
        Schema::create('outlet_opname_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->date('business_date');
            $table->integer('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['outlet_id', 'business_date']);
        });

        DB::statement(
            'ALTER TABLE outlet_opname_sequences ADD CONSTRAINT outlet_opname_sequences_last_sequence_check CHECK (last_sequence >= 0)'
        );

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('opname_number', 40)->unique();
            $table->string('scope_type', 16)->default('full');
            $table->jsonb('scope_meta')->nullable();
            $table->string('status', 16)->default('draft');
            $table->boolean('is_blind_count')->default(true);
            $table->timestampTz('cutoff_at', 6)->nullable();
            $table->integer('snapshot_refresh_count')->default(0);
            $table->text('notes')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('cancel_reason')->nullable();

            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();

            $table->timestampTz('submitted_at', 6)->nullable();
            $table->timestampTz('posted_at', 6)->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'created_at']);
        });

        DB::statement(
            "ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_scope_type_check
             CHECK (scope_type IN ('full', 'category', 'selected'))"
        );
        DB::statement(
            "ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_status_check
             CHECK (status IN ('draft', 'in_progress', 'submitted', 'posted', 'cancelled'))"
        );
        DB::statement(
            'ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_snapshot_refresh_count_check
             CHECK (snapshot_refresh_count >= 0)'
        );
        DB::statement(
            'ALTER TABLE stock_opnames ADD CONSTRAINT stock_opnames_version_check
             CHECK (version >= 1)'
        );

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();

            $table->decimal('system_qty_snapshot', 18, 4)->nullable();
            $table->decimal('wac_snapshot', 18, 4)->nullable();
            $table->decimal('counted_qty', 18, 4)->nullable();
            $table->foreignId('input_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('input_qty', 18, 4)->nullable();
            $table->decimal('variance_qty', 18, 4)->nullable();
            $table->decimal('variance_value', 18, 2)->nullable();
            $table->string('reason_code', 40)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignUuid('counted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('counted_at', 6)->nullable();
            $table->boolean('is_recount_flagged')->default(false);
            $table->timestampsTz(6);

            $table->unique(['stock_opname_id', 'raw_material_id']);
            $table->index('raw_material_id');
        });

        DB::statement(
            'ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_counted_qty_check
             CHECK (counted_qty IS NULL OR counted_qty >= 0)'
        );
        DB::statement(
            'ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_input_qty_check
             CHECK (input_qty IS NULL OR input_qty >= 0)'
        );
        DB::statement(
            "ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_reason_code_check
             CHECK (reason_code IS NULL OR reason_code IN (
                'spoilage', 'shrinkage', 'measurement_error',
                'unrecorded_waste', 'found_stock', 'other'
             ))"
        );

        Schema::create('stock_opname_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['stock_opname_id', 'created_at']);
        });

        Schema::create('stock_opname_active_locks', function (Blueprint $table) {
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();

            // One active opname per material per outlet. Locks are taken on
            // start and only released on posted/cancelled (never on reject).
            $table->primary(['outlet_id', 'raw_material_id']);
            $table->index('stock_opname_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_active_locks');
        Schema::dropIfExists('stock_opname_events');
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
        Schema::dropIfExists('outlet_opname_sequences');
    }
};
