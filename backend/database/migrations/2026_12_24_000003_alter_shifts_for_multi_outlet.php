<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table): void {
            $table->unsignedBigInteger('outlet_id')->nullable()->after('id');
            $table->integer('version')->default(0)->after('is_active');
        });

        // Backfill existing shifts to OUTLET-01 (if present).
        $outletId = DB::table('outlets')->where('code', 'OUTLET-01')->value('id');

        if ($outletId !== null) {
            DB::table('shifts')->whereNull('outlet_id')->update(['outlet_id' => $outletId]);
        }

        // Make NOT NULL + FK + CHECK + unique + index.
        DB::statement('ALTER TABLE shifts ALTER COLUMN outlet_id SET NOT NULL');

        Schema::table('shifts', function (Blueprint $table): void {
            $table->foreign('outlet_id')->references('id')->on('outlets')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_version_check CHECK (version >= 0)');

        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_outlet_id_name_unique UNIQUE (outlet_id, name)');

        DB::statement('CREATE INDEX shifts_outlet_active_start_idx ON shifts (outlet_id, is_active, start_time)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS shifts_outlet_active_start_idx');
        DB::statement('ALTER TABLE shifts DROP CONSTRAINT IF EXISTS shifts_outlet_id_name_unique');
        DB::statement('ALTER TABLE shifts DROP CONSTRAINT IF EXISTS shifts_version_check');

        Schema::table('shifts', function (Blueprint $table): void {
            $table->dropForeign(['outlet_id']);
            $table->dropColumn(['outlet_id', 'version']);
        });
    }
};
