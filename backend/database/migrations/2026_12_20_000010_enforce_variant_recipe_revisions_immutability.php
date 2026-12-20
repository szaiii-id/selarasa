<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The revision log is an append-only audit trail. The Eloquent model
     * already throws on update/delete; this trigger enforces the same rule for
     * every connection and every raw query.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_variant_recipe_revision_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'variant_recipe_revisions is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER variant_recipe_revisions_prevent_mutation
            BEFORE UPDATE OR DELETE ON variant_recipe_revisions
            FOR EACH ROW EXECUTE FUNCTION prevent_variant_recipe_revision_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS variant_recipe_revisions_prevent_mutation ON variant_recipe_revisions;
            DROP FUNCTION IF EXISTS prevent_variant_recipe_revision_mutation();
        SQL);
    }
};
