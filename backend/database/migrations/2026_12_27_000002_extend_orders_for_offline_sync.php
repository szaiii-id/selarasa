<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Non-breaking offline metadata on immutable orders plus the trigger
     * exception needed for deferred stock deduction and review resolution
     * (PRD-SR-OFF-001).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('client_order_uuid')->nullable()->after('idempotency_key');
            $table->foreignId('pos_device_id')
                ->nullable()
                ->after('client_order_uuid')
                ->constrained('pos_devices')
                ->restrictOnDelete();
            $table->string('offline_ref_number', 50)->nullable()->after('pos_device_id');
            $table->boolean('is_offline_order')->default(false)->after('offline_ref_number');
            $table->timestampTz('device_occurred_at')->nullable()->after('completed_at');
            $table->timestampTz('offline_occurred_at')->nullable()->after('device_occurred_at');
            $table->timestampTz('synced_at')->nullable()->after('offline_occurred_at');
            $table->string('catalog_version_snapshot', 64)->nullable()->after('synced_at');
            $table->string('inventory_deduction_status', 25)->default('posted')->after('catalog_version_snapshot');
            $table->string('sync_review_status', 25)->default('none')->after('inventory_deduction_status');
        });

        DB::statement(
            'CREATE UNIQUE INDEX orders_client_order_uuid_unique
             ON orders (client_order_uuid)
             WHERE client_order_uuid IS NOT NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX orders_outlet_offline_ref_unique
             ON orders (outlet_id, offline_ref_number)
             WHERE offline_ref_number IS NOT NULL'
        );
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_inventory_deduction_status_check
             CHECK (inventory_deduction_status IN ('posted', 'deferred', 'not_required'))"
        );
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_sync_review_status_check
             CHECK (sync_review_status IN ('none', 'needs_review', 'resolved'))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'completed' OR NEW.status NOT IN ('completed', 'voided') THEN
                    RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                        - 'inventory_deduction_status' - 'sync_review_status')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                        - 'inventory_deduction_status' - 'sync_review_status') THEN
                    RAISE EXCEPTION 'orders are immutable: only the void and offline review fields may change'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.inventory_deduction_status IS DISTINCT FROM OLD.inventory_deduction_status
                   AND NOT (OLD.inventory_deduction_status = 'deferred'
                            AND NEW.inventory_deduction_status = 'posted') THEN
                    RAISE EXCEPTION 'orders inventory_deduction_status only allows deferred -> posted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'completed' OR NEW.status NOT IN ('completed', 'voided') THEN
                    RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at') THEN
                    RAISE EXCEPTION 'orders are immutable: only the void fields may change'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        DB::statement('DROP INDEX IF EXISTS orders_outlet_offline_ref_unique');
        DB::statement('DROP INDEX IF EXISTS orders_client_order_uuid_unique');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_sync_review_status_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_inventory_deduction_status_check');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_device_id');
            $table->dropColumn([
                'client_order_uuid',
                'offline_ref_number',
                'is_offline_order',
                'device_occurred_at',
                'offline_occurred_at',
                'synced_at',
                'catalog_version_snapshot',
                'inventory_deduction_status',
                'sync_review_status',
            ]);
        });
    }
};
