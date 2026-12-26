<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Print job events are an append-only audit trail. The Eloquent model
     * already throws on update/delete; this trigger enforces the same rule for
     * every connection and every raw query.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_print_job_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'print_job_events is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS print_job_events_prevent_mutation ON print_job_events;
            CREATE TRIGGER print_job_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON print_job_events
            FOR EACH ROW EXECUTE FUNCTION prevent_print_job_event_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS print_job_events_prevent_mutation ON print_job_events;
            DROP FUNCTION IF EXISTS prevent_print_job_event_mutation();
        SQL);
    }
};
