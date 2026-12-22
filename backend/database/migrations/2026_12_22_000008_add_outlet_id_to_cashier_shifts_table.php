<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multi-outlet scope for shift sessions (ADR 0003 / Issue #19).
     *
     * `cashier_shift_handovers` needs no column: a handover belongs to one
     * session through `cashier_shift_id` and inherits its outlet.
     *
     * The master `shifts` table stays global for now: it holds shared shift
     * templates (opening hours) and making it per-outlet changes its CRUD
     * contract and unique index without being a blocker for Order POS, since
     * the session row now carries the outlet. That move follows in its own
     * slice, as allowed by ADR 0003.
     */
    public function up(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->foreignId('outlet_id')
                ->nullable()
                ->after('id')
                ->constrained('outlets')
                ->restrictOnDelete();
        });

        $outletId = DB::table('outlets')
            ->where('code', config('outlet.default_code'))
            ->value('id');

        if ($outletId === null) {
            throw new RuntimeException(
                'The default outlet ['.config('outlet.default_code').'] must exist before backfilling cashier_shifts.outlet_id.'
            );
        }

        DB::table('cashier_shifts')->whereNull('outlet_id')->update(['outlet_id' => $outletId]);

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->unsignedBigInteger('outlet_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outlet_id');
        });
    }
};
