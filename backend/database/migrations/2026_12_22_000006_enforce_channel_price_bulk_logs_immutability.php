<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The bulk pricing log is an append-only audit trail. The Eloquent model
     * already throws on update/delete; this trigger enforces the same rule for
     * every connection and every raw query.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_channel_price_bulk_log_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'channel_price_bulk_logs is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER channel_price_bulk_logs_prevent_mutation
            BEFORE UPDATE OR DELETE ON channel_price_bulk_logs
            FOR EACH ROW EXECUTE FUNCTION prevent_channel_price_bulk_log_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS channel_price_bulk_logs_prevent_mutation ON channel_price_bulk_logs;
            DROP FUNCTION IF EXISTS prevent_channel_price_bulk_log_mutation();
        SQL);
    }
};
