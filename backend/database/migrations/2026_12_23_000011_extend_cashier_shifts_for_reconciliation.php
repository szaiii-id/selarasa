<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optimistic version and reconciliation lifecycle for shift sessions
     * (PRD-SR-SHF-002 §7). Old closed shifts become legacy_unreconciled
     * instead of pretending they have a Z-Report.
     */
    public function up(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->integer('version')->default(0)->after('status');
            $table->string('reconciliation_status', 24)->default('open')->after('version');
        });

        DB::statement(
            'ALTER TABLE cashier_shifts ADD CONSTRAINT cashier_shifts_version_check CHECK (version >= 0)'
        );
        DB::statement(
            "ALTER TABLE cashier_shifts ADD CONSTRAINT cashier_shifts_status_check CHECK (status IN ('open', 'closed'))"
        );
        DB::statement(
            "ALTER TABLE cashier_shifts ADD CONSTRAINT cashier_shifts_reconciliation_status_check
             CHECK (reconciliation_status IN ('open', 'pending_count', 'reconciled', 'legacy_unreconciled'))"
        );

        DB::table('cashier_shifts')
            ->where('status', 'closed')
            ->update(['reconciliation_status' => 'legacy_unreconciled']);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE cashier_shifts DROP CONSTRAINT IF EXISTS cashier_shifts_reconciliation_status_check');
        DB::statement('ALTER TABLE cashier_shifts DROP CONSTRAINT IF EXISTS cashier_shifts_status_check');
        DB::statement('ALTER TABLE cashier_shifts DROP CONSTRAINT IF EXISTS cashier_shifts_version_check');

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropColumn(['version', 'reconciliation_status']);
        });
    }
};
