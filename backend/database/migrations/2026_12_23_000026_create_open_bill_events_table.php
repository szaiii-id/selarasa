<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only audit ledger of open bill actions (PRD-SR-OBL-001).
     */
    public function up(): void
    {
        Schema::create('open_bill_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('open_bill_id')->constrained('open_bills')->restrictOnDelete();
            $table->string('event_type', 32);
            $table->foreignUuid('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->char('request_fingerprint', 64)->nullable();
            $table->timestamp('occurred_at', 6);
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['open_bill_id', 'occurred_at']);
            $table->index(['outlet_id', 'event_type', 'occurred_at']);
        });

        DB::statement(
            "ALTER TABLE open_bill_events ADD CONSTRAINT open_bill_events_type_check
             CHECK (event_type IN (
                'BILL_OPENED','ROUND_FIRED','ITEM_VOIDED','TABLE_MOVED','BILL_MERGED_OUT',
                'BILL_MERGED_IN','PROFORMA_PRINTED','PROFORMA_REPRINTED','BILL_SETTLED',
                'BILL_CANCELLED','BILL_FORCE_CANCELLED'
             ))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_open_bill_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'open_bill_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER open_bill_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON open_bill_events
            FOR EACH ROW EXECUTE FUNCTION prevent_open_bill_event_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS open_bill_events_prevent_mutation ON open_bill_events;
            DROP FUNCTION IF EXISTS prevent_open_bill_event_mutation();
        SQL);

        Schema::dropIfExists('open_bill_events');
    }
};
