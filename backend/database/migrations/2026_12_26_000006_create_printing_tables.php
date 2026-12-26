<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Thermal printing (PRD-SR-PRT-001): outlet printers, station routes,
     * print jobs and append-only job events.
     */
    public function up(): void
    {
        Schema::create('outlet_printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('connection_type', 16);
            $table->string('host', 255)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('usb_path', 255)->nullable();
            $table->unsignedSmallInteger('chars_per_line')->default(32);
            $table->boolean('supports_cash_drawer')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['outlet_id', 'name']);
            $table->index(['outlet_id', 'is_active']);
        });

        DB::statement(
            "ALTER TABLE outlet_printers ADD CONSTRAINT outlet_printers_connection_check CHECK (
                connection_type IN ('network', 'usb')
            )"
        );
        DB::statement(
            'ALTER TABLE outlet_printers ADD CONSTRAINT outlet_printers_chars_per_line_check CHECK (
                chars_per_line IN (32, 42, 48)
            )'
        );
        DB::statement(
            "ALTER TABLE outlet_printers ADD CONSTRAINT outlet_printers_target_check CHECK (
                (connection_type = 'network' AND host IS NOT NULL AND host <> '' AND port BETWEEN 1 AND 65535)
                OR (connection_type = 'usb' AND usb_path IS NOT NULL AND usb_path <> '')
            )"
        );
        DB::statement(
            'ALTER TABLE outlet_printers ADD CONSTRAINT outlet_printers_version_check CHECK (version >= 1)'
        );

        Schema::create('print_station_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('station_key', 32);
            $table->string('name', 64);
            $table->string('document_type', 20);
            $table->foreignId('product_category_id')
                ->nullable()
                ->constrained('product_categories')
                ->restrictOnDelete();
            $table->foreignId('printer_id')->constrained('outlet_printers')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->index(['outlet_id', 'document_type', 'is_active']);
        });

        DB::statement(
            "ALTER TABLE print_station_routes ADD CONSTRAINT print_station_routes_document_type_check CHECK (
                document_type IN ('receipt', 'kot', 'proforma', 'void', 'shift_report')
            )"
        );
        DB::statement(
            "ALTER TABLE print_station_routes ADD CONSTRAINT print_station_routes_category_scope_check CHECK (
                product_category_id IS NULL OR document_type = 'kot'
            )"
        );
        DB::statement(
            'ALTER TABLE print_station_routes ADD CONSTRAINT print_station_routes_version_check CHECK (version >= 1)'
        );
        // One default route per station/document type, and one category route
        // per outlet (a category cannot be split across two stations).
        DB::statement(
            'CREATE UNIQUE INDEX print_station_routes_default_unique
             ON print_station_routes (outlet_id, document_type, station_key)
             WHERE product_category_id IS NULL'
        );
        DB::statement(
            'CREATE UNIQUE INDEX print_station_routes_category_unique
             ON print_station_routes (outlet_id, product_category_id)
             WHERE product_category_id IS NOT NULL'
        );

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch_id');
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('printer_id')->nullable()->constrained('outlet_printers')->nullOnDelete();
            $table->string('printer_name_snapshot', 80)->nullable();
            $table->string('station_key', 32)->default('cashier');
            $table->string('station_name_snapshot', 64)->nullable();
            $table->string('document_type', 20);
            $table->string('reference_type', 32)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 80)->nullable();
            $table->unsignedBigInteger('source_job_id')->nullable();
            $table->boolean('is_reprint')->default(false);
            $table->unsignedInteger('copy_number')->default(1);
            $table->string('reprint_reason', 255)->nullable();
            $table->uuid('requested_by')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->uuid('idempotency_key')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('chars_per_line')->default(32);
            $table->jsonb('payload');
            $table->text('content_base64');
            $table->char('content_sha256', 64);
            $table->unsignedInteger('byte_length');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->string('error_message', 255)->nullable();
            $table->timestampTz('printed_at')->nullable();
            $table->timestamps();

            $table->foreign('source_job_id')
                ->references('id')
                ->on('print_jobs')
                ->nullOnDelete();
            $table->index(['outlet_id', 'created_at', 'id']);
            $table->index(['outlet_id', 'document_type']);
            $table->index(['reference_type', 'reference_id']);
            $table->index('status');
            $table->index('batch_id');
        });

        DB::statement(
            "ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_document_type_check CHECK (
                document_type IN ('receipt', 'kot', 'proforma', 'void', 'shift_report', 'open_drawer', 'test_print')
            )"
        );
        DB::statement(
            "ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_status_check CHECK (
                status IN ('pending', 'printed', 'failed')
            )"
        );
        DB::statement(
            'ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_chars_per_line_check CHECK (chars_per_line IN (32, 42, 48))'
        );
        DB::statement(
            'ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_copy_number_check CHECK (copy_number >= 1)'
        );
        DB::statement(
            'ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_byte_length_check CHECK (byte_length BETWEEN 1 AND 262144)'
        );
        DB::statement(
            'ALTER TABLE print_jobs ADD CONSTRAINT print_jobs_attempts_check CHECK (attempts >= 0)'
        );
        DB::statement(
            'CREATE UNIQUE INDEX print_jobs_idempotency_unique
             ON print_jobs (outlet_id, idempotency_key)
             WHERE idempotency_key IS NOT NULL'
        );

        Schema::create('print_job_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_job_id')->constrained('print_jobs')->cascadeOnDelete();
            $table->string('event_type', 32);
            $table->uuid('actor_id')->nullable();
            $table->jsonb('payload')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['print_job_id', 'created_at', 'id']);
        });

        DB::statement(
            "ALTER TABLE print_job_events ADD CONSTRAINT print_job_events_type_check CHECK (
                event_type IN ('created', 'printed', 'failed', 'reprinted', 'drawer_opened', 'test_printed')
            )"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('print_job_events');
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('print_station_routes');
        Schema::dropIfExists('outlet_printers');
    }
};
