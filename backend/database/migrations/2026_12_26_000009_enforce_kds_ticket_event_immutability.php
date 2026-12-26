<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * KDS ticket events are an append-only audit trail. The Eloquent model
     * already throws on update/delete; this trigger enforces the rule for
     * every connection and every raw query.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_kds_ticket_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'kds_ticket_events is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS kds_ticket_events_prevent_mutation ON kds_ticket_events;
            CREATE TRIGGER kds_ticket_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON kds_ticket_events
            FOR EACH ROW EXECUTE FUNCTION prevent_kds_ticket_event_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS kds_ticket_events_prevent_mutation ON kds_ticket_events;
            DROP FUNCTION IF EXISTS prevent_kds_ticket_event_mutation();
        SQL);
    }
};
