<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Split Bill v1: flat open bill groups (PRD-SR-OBL-002).
     *
     * Occupancy lives on open_bill_groups so one table can have multiple open
     * bills in the same group while a new group is still blocked until every
     * open bill in the active group is closed. Existing bills are backfilled
     * one group each, preserving the previous "one open bill per table" state.
     */
    public function up(): void
    {
        Schema::create('open_bill_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->restrictOnDelete();
            $table->timestamp('closed_at', 6)->nullable();
            $table->integer('version')->default(0);
            $table->timestamps();

            $table->index(['outlet_id', 'closed_at']);
        });

        DB::statement(
            'ALTER TABLE open_bill_groups ADD CONSTRAINT open_bill_groups_version_check CHECK (version >= 0)'
        );
        DB::statement(
            'CREATE UNIQUE INDEX open_bill_groups_dining_table_open_unique
             ON open_bill_groups (dining_table_id)
             WHERE closed_at IS NULL AND dining_table_id IS NOT NULL'
        );

        Schema::table('open_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('split_group_id')->nullable();
        });

        DB::table('open_bills')
            ->select(['id', 'outlet_id', 'dining_table_id', 'status', 'settled_at', 'cancelled_at', 'created_at', 'updated_at'])
            ->orderBy('id')
            ->chunkById(500, function ($bills): void {
                foreach ($bills as $bill) {
                    $closedAt = $bill->status === 'open'
                        ? null
                        : ($bill->settled_at ?? $bill->cancelled_at ?? $bill->updated_at ?? now());

                    $groupId = DB::table('open_bill_groups')->insertGetId([
                        'outlet_id' => $bill->outlet_id,
                        'dining_table_id' => $bill->dining_table_id,
                        'closed_at' => $closedAt,
                        'version' => 0,
                        'created_at' => $bill->created_at ?? now(),
                        'updated_at' => $bill->updated_at ?? now(),
                    ]);

                    DB::table('open_bills')
                        ->where('id', $bill->id)
                        ->update(['split_group_id' => $groupId]);
                }
            });

        DB::statement('ALTER TABLE open_bills ALTER COLUMN split_group_id SET NOT NULL');
        DB::statement(
            'ALTER TABLE open_bills ADD CONSTRAINT open_bills_split_group_id_foreign
             FOREIGN KEY (split_group_id) REFERENCES open_bill_groups(id) ON DELETE RESTRICT'
        );
        DB::statement(
            'CREATE INDEX open_bills_split_group_id_status_index ON open_bills (split_group_id, status)'
        );

        DB::statement('DROP INDEX IF EXISTS open_bills_dining_table_open_unique');

        DB::statement('ALTER TABLE open_bill_events DROP CONSTRAINT IF EXISTS open_bill_events_type_check');
        DB::statement(
            "ALTER TABLE open_bill_events ADD CONSTRAINT open_bill_events_type_check
             CHECK (event_type IN (
                'BILL_OPENED','ROUND_FIRED','ITEM_VOIDED','TABLE_MOVED','BILL_MERGED_OUT',
                'BILL_MERGED_IN','PROFORMA_PRINTED','PROFORMA_REPRINTED','BILL_SETTLED',
                'BILL_CANCELLED','BILL_FORCE_CANCELLED','BILL_SPLIT_OUT','BILL_SPLIT_IN'
             ))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE open_bill_events DROP CONSTRAINT IF EXISTS open_bill_events_type_check');
        DB::statement(
            "ALTER TABLE open_bill_events ADD CONSTRAINT open_bill_events_type_check
             CHECK (event_type IN (
                'BILL_OPENED','ROUND_FIRED','ITEM_VOIDED','TABLE_MOVED','BILL_MERGED_OUT',
                'BILL_MERGED_IN','PROFORMA_PRINTED','PROFORMA_REPRINTED','BILL_SETTLED',
                'BILL_CANCELLED','BILL_FORCE_CANCELLED'
             ))"
        );

        DB::statement('DROP INDEX IF EXISTS open_bills_split_group_id_status_index');
        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_split_group_id_foreign');
        DB::statement('ALTER TABLE open_bills DROP COLUMN IF EXISTS split_group_id');

        // Safe while at most one open bill exists per table, as before this migration.
        DB::statement(
            "CREATE UNIQUE INDEX open_bills_dining_table_open_unique
             ON open_bills (dining_table_id)
             WHERE status = 'open' AND dining_table_id IS NOT NULL"
        );

        Schema::dropIfExists('open_bill_groups');
    }
};
