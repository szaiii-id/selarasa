<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reconciliation thresholds per outlet (PRD-SR-SHF-002 §7).
     *
     * Follows the outlet_catalog_settings pattern: one row per outlet, a
     * version for optimistic updates, and the default outlet backfilled.
     */
    public function up(): void
    {
        Schema::create('outlet_reconciliation_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->decimal('cash_out_approval_threshold', 18, 2)->default(100000.00);
            $table->decimal('variance_note_threshold', 18, 2)->default(0.00);
            $table->boolean('blind_close_enabled')->default(true);
            $table->boolean('enforce_cash_out_balance_guard')->default(true);
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE outlet_reconciliation_settings ADD CONSTRAINT outlet_reconciliation_settings_cash_out_threshold_check
             CHECK (cash_out_approval_threshold >= 0)'
        );
        DB::statement(
            'ALTER TABLE outlet_reconciliation_settings ADD CONSTRAINT outlet_reconciliation_settings_variance_threshold_check
             CHECK (variance_note_threshold >= 0)'
        );
        DB::statement(
            'ALTER TABLE outlet_reconciliation_settings ADD CONSTRAINT outlet_reconciliation_settings_version_check
             CHECK (version >= 0)'
        );

        $outletId = DB::table('outlets')->where('code', config('outlet.default_code'))->value('id');

        if ($outletId !== null) {
            DB::table('outlet_reconciliation_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'cash_out_approval_threshold' => 100000.00,
                    'variance_note_threshold' => 0.00,
                    'blind_close_enabled' => true,
                    'enforce_cash_out_balance_guard' => true,
                    'version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_reconciliation_settings');
    }
};
