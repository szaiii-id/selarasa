<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Versioned append-only MDR rates (PRD-SR-PAY-003 §4.1 / DL-PAY3-09).
     *
     * Nominal tiers are inclusive while time intervals are half-open
     * [effective_from, effective_to). Anti-overlap is enforced at the database
     * layer without btree_gist; application writes additionally serialize on
     * outlets (outlet-scoped rows) or payment_global_locks('mdr_rates_global').
     */
    public function up(): void
    {
        Schema::create('payment_mdr_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('payment_method', 30)->default('qris');
            $table->decimal('min_amount', 18, 2)->default(0);
            $table->decimal('max_amount', 18, 2)->nullable();
            $table->decimal('percent_rate', 7, 4)->default(0);
            $table->decimal('fixed_fee', 18, 2)->default(0);
            $table->string('fee_bearer', 20)->default('merchant');
            $table->timestampTz('effective_from', 6);
            $table->timestampTz('effective_to', 6)->nullable();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'provider', 'payment_method', 'effective_from'], 'payment_mdr_rates_lookup_index');
        });

        DB::statement(
            "ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            "ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_method_check
             CHECK (payment_method IN ('qris'))"
        );
        DB::statement(
            'ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_min_amount_check
             CHECK (min_amount >= 0)'
        );
        DB::statement(
            'ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_max_amount_check
             CHECK (max_amount IS NULL OR max_amount >= min_amount)'
        );
        DB::statement(
            'ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_percent_rate_check
             CHECK (percent_rate BETWEEN 0 AND 100)'
        );
        DB::statement(
            'ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_fixed_fee_check
             CHECK (fixed_fee >= 0)'
        );
        DB::statement(
            "ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_fee_bearer_check
             CHECK (fee_bearer IN ('merchant'))"
        );
        DB::statement(
            'ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_effective_period_check
             CHECK (effective_to IS NULL OR effective_to > effective_from)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION payment_mdr_rates_guard()
            RETURNS trigger AS $$
            DECLARE
                max_numeric numeric := 9999999999999999.99;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'payment_mdr_rates is append-only: DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF OLD.effective_to IS NOT NULL THEN
                        RAISE EXCEPTION 'payment_mdr_rates effective_to may only be closed once'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.effective_to IS NULL OR NEW.effective_to <= OLD.effective_from THEN
                        RAISE EXCEPTION 'payment_mdr_rates UPDATE may only close effective_to after effective_from'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF (to_jsonb(NEW) - 'effective_to' - 'updated_at')
                       IS DISTINCT FROM
                       (to_jsonb(OLD) - 'effective_to' - 'updated_at') THEN
                        RAISE EXCEPTION 'payment_mdr_rates is append-only: only effective_to may change once'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF EXISTS (
                        SELECT 1
                        FROM payment_mdr_rates r
                        WHERE r.id IS DISTINCT FROM NEW.id
                          AND COALESCE(r.outlet_id, 0) = COALESCE(NEW.outlet_id, 0)
                          AND r.provider = NEW.provider
                          AND r.payment_method = NEW.payment_method
                          AND NEW.min_amount <= COALESCE(r.max_amount, max_numeric)
                          AND COALESCE(NEW.max_amount, max_numeric) >= r.min_amount
                          AND NEW.effective_from < COALESCE(r.effective_to, 'infinity'::timestamptz)
                          AND COALESCE(NEW.effective_to, 'infinity'::timestamptz) > r.effective_from
                    ) THEN
                        RAISE EXCEPTION 'payment_mdr_rates overlap with another rate (same outlet, provider, method, amount tier and effective period)'
                            USING ERRCODE = 'exclusion_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                -- INSERT
                IF EXISTS (
                    SELECT 1
                    FROM payment_mdr_rates r
                    WHERE COALESCE(r.outlet_id, 0) = COALESCE(NEW.outlet_id, 0)
                      AND r.provider = NEW.provider
                      AND r.payment_method = NEW.payment_method
                      AND NEW.min_amount <= COALESCE(r.max_amount, max_numeric)
                      AND COALESCE(NEW.max_amount, max_numeric) >= r.min_amount
                      AND NEW.effective_from < COALESCE(r.effective_to, 'infinity'::timestamptz)
                      AND COALESCE(NEW.effective_to, 'infinity'::timestamptz) > r.effective_from
                ) THEN
                    RAISE EXCEPTION 'payment_mdr_rates overlap with another rate (same outlet, provider, method, amount tier and effective period)'
                        USING ERRCODE = 'exclusion_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_mdr_rates_guard ON payment_mdr_rates;
            CREATE TRIGGER payment_mdr_rates_guard
            BEFORE INSERT OR UPDATE OR DELETE ON payment_mdr_rates
            FOR EACH ROW EXECUTE FUNCTION payment_mdr_rates_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS payment_mdr_rates_guard ON payment_mdr_rates;
            DROP FUNCTION IF EXISTS payment_mdr_rates_guard();
        SQL);

        Schema::dropIfExists('payment_mdr_rates');
    }
};
