<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kitchen Display System (PRD-SR-KDS-001 v1.1): stations, optional
     * routing overrides, tickets/items/voids and the dedicated kitchen role.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        DB::statement(
            "ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (
                role IN ('admin', 'manager', 'inventory', 'cashier', 'kitchen')
            )"
        );

        Schema::create('kds_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 100);
            $table->string('role', 20);
            $table->foreignId('linked_printer_id')
                ->nullable()
                ->constrained('outlet_printers')
                ->nullOnDelete();
            $table->unsignedSmallInteger('warning_minutes')->default(10);
            $table->unsignedSmallInteger('overdue_minutes')->default(15);
            $table->unsignedSmallInteger('recall_window_minutes')->default(120);
            $table->boolean('sound_enabled')->default(true);
            $table->boolean('is_default_for_role')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->timestamps();

            $table->unique(['outlet_id', 'code']);
            $table->index(['outlet_id', 'role', 'is_active']);
        });

        DB::statement(
            "ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_role_check CHECK (
                role IN ('kitchen', 'bar', 'checker')
            )"
        );
        DB::statement(
            'ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_warning_check CHECK (
                warning_minutes BETWEEN 1 AND 120
            )'
        );
        DB::statement(
            'ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_overdue_check CHECK (
                overdue_minutes > warning_minutes AND overdue_minutes <= 240
            )'
        );
        DB::statement(
            'ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_recall_check CHECK (
                recall_window_minutes BETWEEN 5 AND 720
            )'
        );
        DB::statement(
            'ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_version_check CHECK (version >= 1)'
        );
        DB::statement(
            "ALTER TABLE kds_stations ADD CONSTRAINT kds_stations_checker_printer_check CHECK (
                role <> 'checker' OR linked_printer_id IS NULL
            )"
        );
        DB::statement(
            'CREATE UNIQUE INDEX kds_stations_default_role_unique
             ON kds_stations (outlet_id, role)
             WHERE is_default_for_role = true AND is_active = true'
        );
        DB::statement(
            'CREATE UNIQUE INDEX kds_stations_linked_printer_unique
             ON kds_stations (outlet_id, linked_printer_id)
             WHERE linked_printer_id IS NOT NULL AND is_active = true'
        );

        Schema::create('kds_station_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('scope_type', 20);
            $table->foreignId('category_id')
                ->nullable()
                ->constrained('product_categories')
                ->restrictOnDelete();
            $table->foreignId('product_id')
                ->nullable()
                ->constrained('products')
                ->restrictOnDelete();
            $table->foreignId('station_id')->constrained('kds_stations')->restrictOnDelete();
            $table->timestamps();

            $table->index(['outlet_id', 'station_id']);
            $table->index(['outlet_id', 'scope_type']);
        });

        DB::statement(
            "ALTER TABLE kds_station_routes ADD CONSTRAINT kds_station_routes_scope_type_check CHECK (
                scope_type IN ('category', 'product')
            )"
        );
        DB::statement(
            "ALTER TABLE kds_station_routes ADD CONSTRAINT kds_station_routes_scope_xor_check CHECK (
                (scope_type = 'category' AND category_id IS NOT NULL AND product_id IS NULL)
                OR (scope_type = 'product' AND product_id IS NOT NULL AND category_id IS NULL)
            )"
        );
        DB::statement(
            'CREATE UNIQUE INDEX kds_station_routes_category_unique
             ON kds_station_routes (outlet_id, category_id)
             WHERE scope_type = \'category\''
        );
        DB::statement(
            'CREATE UNIQUE INDEX kds_station_routes_product_unique
             ON kds_station_routes (outlet_id, product_id)
             WHERE scope_type = \'product\''
        );

        Schema::create('kds_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('station_id')->constrained('kds_stations')->restrictOnDelete();
            $table->string('idempotency_key', 140)->unique();
            $table->string('source_group_key', 100);
            $table->string('source_type', 25);
            $table->foreignId('open_bill_id')
                ->nullable()
                ->constrained('open_bills')
                ->nullOnDelete();
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->nullOnDelete();
            $table->integer('round_no')->nullable();
            $table->string('ticket_number', 40);
            $table->string('table_label', 80)->nullable();
            $table->string('guest_label', 80)->nullable();
            $table->string('channel_name', 60);
            $table->string('status', 25)->default('new');
            $table->integer('recalled_count')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('bumped_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('recalled_at')->nullable();
            $table->foreignUuid('bumped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('version')->default(1);
            $table->timestamps();

            $table->index(['outlet_id', 'station_id', 'status', 'updated_at']);
            $table->index(['outlet_id', 'source_group_key']);
            $table->index(['open_bill_id', 'status']);
            $table->index(['order_id']);
        });

        DB::statement(
            "ALTER TABLE kds_tickets ADD CONSTRAINT kds_tickets_source_type_check CHECK (
                source_type IN ('open_bill_round', 'direct_order')
            )"
        );
        DB::statement(
            "ALTER TABLE kds_tickets ADD CONSTRAINT kds_tickets_status_check CHECK (
                status IN ('new', 'in_progress', 'ready', 'bumped', 'cancelled')
            )"
        );
        DB::statement(
            'ALTER TABLE kds_tickets ADD CONSTRAINT kds_tickets_version_check CHECK (version >= 1)'
        );
        DB::statement(
            'ALTER TABLE kds_tickets ADD CONSTRAINT kds_tickets_recalled_count_check CHECK (recalled_count >= 0)'
        );

        Schema::create('kds_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kds_ticket_id')->constrained('kds_tickets')->restrictOnDelete();
            $table->foreignId('open_bill_item_id')
                ->nullable()
                ->constrained('open_bill_items')
                ->nullOnDelete();
            $table->foreignId('order_item_id')
                ->nullable()
                ->constrained('order_items')
                ->nullOnDelete();
            $table->string('product_name_snapshot', 160);
            $table->string('variant_snapshot', 120)->nullable();
            $table->jsonb('modifiers_snapshot')->default('[]');
            $table->integer('quantity');
            $table->integer('voided_qty')->default(0);
            $table->integer('acked_void_qty')->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 25)->default('new');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->string('last_void_reason', 255)->nullable();
            $table->string('last_void_by_name', 120)->nullable();
            $table->timestampTz('last_void_at')->nullable();
            $table->timestamps();

            $table->index(['kds_ticket_id', 'status']);
            $table->index(['open_bill_item_id']);
            $table->index(['order_item_id']);
        });

        DB::statement(
            'ALTER TABLE kds_ticket_items ADD CONSTRAINT kds_ticket_items_quantity_check CHECK (quantity > 0)'
        );
        DB::statement(
            'ALTER TABLE kds_ticket_items ADD CONSTRAINT kds_ticket_items_voided_qty_check CHECK (
                voided_qty >= 0 AND voided_qty <= quantity
            )'
        );
        DB::statement(
            'ALTER TABLE kds_ticket_items ADD CONSTRAINT kds_ticket_items_acked_void_qty_check CHECK (
                acked_void_qty >= 0 AND acked_void_qty <= voided_qty
            )'
        );
        DB::statement(
            "ALTER TABLE kds_ticket_items ADD CONSTRAINT kds_ticket_items_status_check CHECK (
                status IN ('new', 'in_progress', 'ready', 'cancelled')
            )"
        );

        Schema::create('kds_ticket_item_voids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kds_ticket_item_id')->constrained('kds_ticket_items')->restrictOnDelete();
            $table->string('source_key', 120)->unique();
            $table->integer('voided_qty');
            $table->string('reason', 255)->nullable();
            $table->string('voided_by_name', 120)->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement(
            'ALTER TABLE kds_ticket_item_voids ADD CONSTRAINT kds_ticket_item_voids_qty_check CHECK (voided_qty > 0)'
        );

        Schema::create('kds_ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kds_ticket_id')->constrained('kds_tickets')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('payload')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['kds_ticket_id', 'created_at', 'id']);
        });

        DB::statement(
            "ALTER TABLE kds_ticket_events ADD CONSTRAINT kds_ticket_events_type_check CHECK (
                event_type IN (
                    'ticket_created', 'item_started', 'item_ready', 'ticket_started',
                    'ticket_ready', 'ticket_bumped', 'ticket_recalled', 'void_notified',
                    'void_acked', 'table_updated', 'ticket_cancelled'
                )
            )"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('kds_ticket_events');
        Schema::dropIfExists('kds_ticket_item_voids');
        Schema::dropIfExists('kds_ticket_items');
        Schema::dropIfExists('kds_tickets');
        Schema::dropIfExists('kds_station_routes');
        Schema::dropIfExists('kds_stations');

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        DB::statement(
            "ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (
                role IN ('admin', 'manager', 'inventory', 'cashier')
            )"
        );
    }
};
