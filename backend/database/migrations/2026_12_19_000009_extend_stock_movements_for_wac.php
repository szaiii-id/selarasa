<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Costing columns for the immutable movement ledger.
     *
     * Legacy rows are re-typed into the new vocabulary and get their signed
     * `qty_delta`; the old `quantity`/`balance_*` columns stay for the locked
     * API contract but are widened so conversions no longer lose precision.
     */
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE stock_movements
                ALTER COLUMN quantity TYPE NUMERIC(18,4) USING quantity::NUMERIC(18,4),
                ALTER COLUMN balance_before TYPE NUMERIC(18,4) USING balance_before::NUMERIC(18,4),
                ALTER COLUMN balance_after TYPE NUMERIC(18,4) USING balance_after::NUMERIC(18,4)'
        );
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->restrictOnDelete();
            $table->decimal('qty_delta', 18, 4)->nullable();

            $table->foreignId('input_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('input_qty', 18, 4)->nullable();
            $table->string('cost_input_mode', 20)->nullable();

            $table->decimal('gross_total_cost', 18, 2)->nullable();
            $table->decimal('discount_amount', 18, 2)->nullable();
            $table->decimal('allocated_extra_cost', 18, 2)->nullable();
            $table->decimal('net_total_cost', 18, 2)->nullable();

            $table->decimal('unit_cost_snapshot', 18, 4)->nullable();
            $table->decimal('wac_before', 18, 4)->nullable();
            $table->decimal('wac_after', 18, 4)->nullable();
            $table->decimal('value_before', 18, 4)->nullable();
            $table->decimal('value_delta', 18, 4)->nullable();
            $table->decimal('value_after', 18, 4)->nullable();

            $table->string('cost_source', 30)->nullable();

            // Corrections are new REVERSAL rows pointing at the original.
            $table->foreignId('reference_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();

            // Optional in this slice; required once the UI/k6 send it.
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->string('request_fingerprint', 64)->nullable();

            // PostgreSQL does not index foreign keys automatically.
            $table->index('outlet_id', 'stock_movements_outlet_id_index');
            $table->index('input_unit_id', 'stock_movements_input_unit_id_index');
            $table->index('reference_movement_id', 'stock_movements_reference_movement_id_index');
            $table->index('approved_by', 'stock_movements_approved_by_index');
        });

        DB::statement(
            "ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_cost_input_mode_check
             CHECK (cost_input_mode IS NULL OR cost_input_mode IN ('total', 'per_unit'))"
        );

        DB::statement(
            'ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_net_cost_non_negative_check
             CHECK (net_total_cost IS NULL OR net_total_cost >= 0)'
        );

        // Re-typing and backfilling the ledger is an explicit maintenance
        // operation; the immutability trigger (a later migration) allows it
        // only inside a transaction that opts in like this.
        DB::statement("SET LOCAL app.stock_movement_maintenance = 'on'");

        $outletId = DB::table('outlets')->where('code', 'OUTLET-01')->value('id');

        if ($outletId !== null) {
            DB::table('stock_movements')->update(['outlet_id' => $outletId]);
        }

        DB::table('stock_movements')->update(['qty_delta' => DB::raw('quantity')]);

        DB::table('stock_movements')
            ->where('movement_type', 'IN')
            ->update(['movement_type' => 'PURCHASE_IN', 'cost_source' => 'legacy_unvalued']);

        DB::table('stock_movements')
            ->where('movement_type', 'OUT')
            ->update(['movement_type' => 'MANUAL_OUT']);

        DB::table('stock_movements')
            ->where('movement_type', 'ADJUSTMENT')
            ->update(['movement_type' => 'MANUAL_ADJUST']);

        DB::statement("SET LOCAL app.stock_movement_maintenance = 'off'");

        DB::statement('ALTER TABLE stock_movements ALTER COLUMN outlet_id SET NOT NULL');
        DB::statement('ALTER TABLE stock_movements ALTER COLUMN qty_delta SET NOT NULL');
    }

    public function down(): void
    {
        // Collapse the new vocabulary back into the legacy three types so the
        // original model and API contract keep working after a rollback.
        DB::statement("SET LOCAL app.stock_movement_maintenance = 'on'");

        DB::table('stock_movements')->whereIn('movement_type', ['PURCHASE_IN', 'BONUS_IN'])->update(['movement_type' => 'IN']);
        DB::table('stock_movements')->whereIn('movement_type', ['MANUAL_OUT', 'WASTE_OUT'])->update(['movement_type' => 'OUT']);
        DB::table('stock_movements')->whereIn('movement_type', ['MANUAL_ADJUST', 'REVERSAL'])->update(['movement_type' => 'ADJUSTMENT']);

        DB::statement("SET LOCAL app.stock_movement_maintenance = 'off'");

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropUnique('stock_movements_idempotency_key_unique');

            $table->dropForeign(['outlet_id']);
            $table->dropForeign(['input_unit_id']);
            $table->dropForeign(['reference_movement_id']);
            $table->dropForeign(['approved_by']);

            $table->dropIndex('stock_movements_outlet_id_index');
            $table->dropIndex('stock_movements_input_unit_id_index');
            $table->dropIndex('stock_movements_reference_movement_id_index');
            $table->dropIndex('stock_movements_approved_by_index');

            $table->dropColumn([
                'outlet_id',
                'qty_delta',
                'input_unit_id',
                'input_qty',
                'cost_input_mode',
                'gross_total_cost',
                'discount_amount',
                'allocated_extra_cost',
                'net_total_cost',
                'unit_cost_snapshot',
                'wac_before',
                'wac_after',
                'value_before',
                'value_delta',
                'value_after',
                'cost_source',
                'reference_movement_id',
                'approved_by',
                'idempotency_key',
                'request_fingerprint',
            ]);
        });

        DB::statement(
            'ALTER TABLE stock_movements
                ALTER COLUMN quantity TYPE NUMERIC(10,2) USING quantity::NUMERIC(10,2),
                ALTER COLUMN balance_before TYPE NUMERIC(10,2) USING balance_before::NUMERIC(10,2),
                ALTER COLUMN balance_after TYPE NUMERIC(10,2) USING balance_after::NUMERIC(10,2)'
        );
    }
};
