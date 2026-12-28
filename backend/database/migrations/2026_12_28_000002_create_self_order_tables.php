<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_self_order_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->boolean('self_order_enabled')->default(false);
            $table->boolean('self_order_require_confirmation')->default(true);
            $table->foreignId('self_order_sales_channel_id')->nullable()->constrained('sales_channels')->restrictOnDelete();
            $table->unsignedSmallInteger('max_pending_per_table')->default(3);
            $table->unsignedSmallInteger('max_items_per_request')->default(30);
            $table->unsignedSmallInteger('request_ttl_minutes')->default(30);
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement('ALTER TABLE outlet_self_order_settings ADD CONSTRAINT outlet_self_order_settings_max_pending_check CHECK (max_pending_per_table BETWEEN 1 AND 10)');
        DB::statement('ALTER TABLE outlet_self_order_settings ADD CONSTRAINT outlet_self_order_settings_max_items_check CHECK (max_items_per_request BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE outlet_self_order_settings ADD CONSTRAINT outlet_self_order_settings_ttl_check CHECK (request_ttl_minutes BETWEEN 5 AND 180)');
        foreach (DB::table('outlets')->pluck('id') as $outletId) {
            DB::table('outlet_self_order_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'self_order_enabled' => false,
                    'self_order_require_confirmation' => true,
                    'self_order_sales_channel_id' => null,
                    'max_pending_per_table' => 3,
                    'max_items_per_request' => 30,
                    'request_ttl_minutes' => 30,
                    'version' => 0,
                    'updated_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        Schema::create('table_qr_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('status', 20)->default('active');
            $table->text('revoked_reason')->nullable();
            $table->timestampTz('last_scanned_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['outlet_id', 'status']);
        });
        DB::statement("ALTER TABLE table_qr_tokens ADD CONSTRAINT table_qr_tokens_status_check CHECK (status IN ('active','revoked'))");
        DB::statement("CREATE UNIQUE INDEX table_qr_tokens_active_table_unique ON table_qr_tokens (dining_table_id) WHERE status = 'active'");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_table_qr_token_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'table_qr_tokens cannot be deleted';
                END IF;

                IF NEW.token_hash <> OLD.token_hash
                   OR NEW.outlet_id <> OLD.outlet_id
                   OR NEW.dining_table_id <> OLD.dining_table_id
                   OR NEW.created_by <> OLD.created_by THEN
                    RAISE EXCEPTION 'table_qr_tokens identity columns are immutable';
                END IF;

                IF OLD.status = 'revoked' THEN
                    IF (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                        RAISE EXCEPTION 'table_qr_tokens revoked rows are immutable';
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.status = 'active' AND NEW.status = 'active' THEN
                    IF (to_jsonb(NEW) - 'last_scanned_at' - 'updated_at')
                       IS DISTINCT FROM (to_jsonb(OLD) - 'last_scanned_at' - 'updated_at') THEN
                        RAISE EXCEPTION 'table_qr_tokens only allow last_scanned_at updates while active';
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.status = 'active' AND NEW.status = 'revoked' THEN
                    IF NEW.revoked_at IS NULL THEN
                        RAISE EXCEPTION 'table_qr_tokens revoked_at is required';
                    END IF;
                    IF (to_jsonb(NEW) - 'status' - 'revoked_reason' - 'revoked_by' - 'revoked_at' - 'updated_at')
                       IS DISTINCT FROM
                       (to_jsonb(OLD) - 'status' - 'revoked_reason' - 'revoked_by' - 'revoked_at' - 'updated_at') THEN
                        RAISE EXCEPTION 'table_qr_tokens only allow active -> revoked transition';
                    END IF;
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'table_qr_tokens only allow active -> revoked transition';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER table_qr_tokens_prevent_mutation
            BEFORE UPDATE OR DELETE ON table_qr_tokens
            FOR EACH ROW EXECUTE FUNCTION prevent_table_qr_token_mutation();
        SQL);

        DB::unprepared('DROP SEQUENCE IF EXISTS self_order_request_code_seq');
        DB::unprepared('CREATE SEQUENCE self_order_request_code_seq START 1');

        Schema::create('self_order_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('table_qr_token_id')->constrained('table_qr_tokens')->restrictOnDelete();
            $table->string('request_code', 32)->unique();
            $table->char('tracking_token_hash', 64)->unique();
            $table->string('idempotency_key', 64);
            $table->char('request_payload_hash', 64);
            $table->string('status', 30)->default('pending_confirmation');
            $table->string('guest_name', 60)->nullable();
            $table->string('order_note', 250)->nullable();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->decimal('subtotal', 18, 2);
            $table->decimal('discount_amount', 18, 2)->default(0);
            $table->decimal('service_charge_amount', 18, 2)->default(0);
            $table->decimal('tax_amount', 18, 2)->default(0);
            $table->decimal('estimated_total', 18, 2);
            $table->timestampTz('expires_at');
            $table->foreignId('open_bill_id')->nullable()->constrained('open_bills')->restrictOnDelete();
            $table->integer('open_bill_round_no')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('reject_reason', 250)->nullable();
            $table->timestamps();
            $table->unique(['table_qr_token_id', 'idempotency_key']);
            $table->index(['outlet_id', 'status', 'created_at']);
            $table->index(['dining_table_id', 'status', 'expires_at']);
        });
        DB::statement("ALTER TABLE self_order_requests ADD CONSTRAINT self_order_requests_status_check CHECK (status IN ('pending_confirmation','confirmed','rejected','expired','cancelled'))");

        Schema::create('self_order_request_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('self_order_request_id')->constrained('self_order_requests')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->string('item_name_snapshot', 160);
            $table->string('variant_name_snapshot', 120)->nullable();
            $table->decimal('unit_price_snapshot', 18, 2);
            $table->integer('qty');
            $table->jsonb('modifiers_snapshot')->default('[]');
            $table->decimal('modifiers_total_snapshot', 18, 2)->default(0);
            $table->decimal('line_total', 18, 2);
            $table->string('item_note', 180)->nullable();
            $table->timestamps();
            $table->index('self_order_request_id');
        });
        DB::statement('ALTER TABLE self_order_request_items ADD CONSTRAINT self_order_request_items_qty_check CHECK (qty BETWEEN 1 AND 99)');
        DB::statement('ALTER TABLE self_order_request_items ADD CONSTRAINT self_order_request_items_price_check CHECK (unit_price_snapshot >= 0 AND modifiers_total_snapshot >= 0 AND line_total >= 0)');

        Schema::create('self_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('table_qr_token_id')->nullable()->constrained('table_qr_tokens')->restrictOnDelete();
            $table->foreignId('self_order_request_id')->nullable()->constrained('self_order_requests')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['outlet_id', 'event_type', 'created_at']);
            $table->index('self_order_request_id');
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_self_order_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'self_order_events is append-only: % is not allowed', TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER self_order_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON self_order_events
            FOR EACH ROW EXECUTE FUNCTION prevent_self_order_event_mutation();
        SQL);

        Schema::table('open_bill_items', function (Blueprint $table): void {
            $table->foreignId('self_order_request_id')
                ->nullable()
                ->after('open_bill_id')
                ->constrained('self_order_requests')
                ->restrictOnDelete();
        });
        Schema::table('kds_tickets', function (Blueprint $table): void {
            $table->boolean('is_self_order')->default(false)->after('source_type');
        });
    }

    public function down(): void
    {
        Schema::table('kds_tickets', function (Blueprint $table): void {
            $table->dropColumn('is_self_order');
        });
        Schema::table('open_bill_items', function (Blueprint $table): void {
            $table->dropForeign(['self_order_request_id']);
            $table->dropColumn('self_order_request_id');
        });
        DB::unprepared('DROP TRIGGER IF EXISTS self_order_events_prevent_mutation ON self_order_events');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_self_order_event_mutation()');
        Schema::dropIfExists('self_order_events');
        Schema::dropIfExists('self_order_request_items');
        Schema::dropIfExists('self_order_requests');
        DB::unprepared('DROP SEQUENCE IF EXISTS self_order_request_code_seq');
        DB::unprepared('DROP TRIGGER IF EXISTS table_qr_tokens_prevent_mutation ON table_qr_tokens');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_table_qr_token_mutation()');
        Schema::dropIfExists('table_qr_tokens');
        Schema::dropIfExists('outlet_self_order_settings');
    }
};
