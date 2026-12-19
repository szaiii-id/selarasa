<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pending cost approvals: an anomalous purchase entered by the inventory
     * role is stored here (with a fingerprint of the canonical payload) until
     * an admin or manager approves or rejects it. The balance only changes
     * when the approval writes a stock movement.
     */
    public function up(): void
    {
        Schema::create('stock_movement_requests', function (Blueprint $table) {
            $table->id();

            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();

            $table->string('movement_type', 30);
            $table->jsonb('payload');

            // SHA-256 of the canonical payload (+ requester), so a resubmission
            // can be compared byte-for-byte with the stored request.
            $table->string('request_fingerprint', 64);

            $table->string('status', 20)->default('pending');

            // Review context captured at submission time.
            $table->decimal('variance_percent', 8, 2)->nullable();
            $table->decimal('unit_cost_snapshot', 18, 4)->nullable();
            $table->decimal('wac_before', 18, 4)->nullable();

            // Optional in this slice, like the movement endpoint.
            $table->string('idempotency_key', 100)->nullable()->unique();

            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();

            // One movement is produced by at most one approved request.
            $table->foreignId('resulting_movement_id')->nullable()->unique()
                ->constrained('stock_movements')->restrictOnDelete();

            $table->timestamps();

            // PostgreSQL does not index foreign keys automatically.
            $table->index('outlet_id', 'stock_movement_requests_outlet_id_index');
            $table->index('raw_material_id', 'stock_movement_requests_raw_material_id_index');
            $table->index('requested_by', 'stock_movement_requests_requested_by_index');
            $table->index('reviewed_by', 'stock_movement_requests_reviewed_by_index');
            $table->index('resulting_movement_id', 'stock_movement_requests_resulting_movement_id_index');
            $table->index(['status', 'created_at'], 'stock_movement_requests_status_created_at_index');
        });

        DB::statement(
            "ALTER TABLE stock_movement_requests ADD CONSTRAINT stock_movement_requests_status_check
             CHECK (status IN ('pending', 'approved', 'rejected'))"
        );

        DB::statement(
            'ALTER TABLE stock_movement_requests ADD CONSTRAINT stock_movement_requests_variance_percent_range_check
             CHECK (variance_percent IS NULL OR variance_percent BETWEEN -10000 AND 10000)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movement_requests');
    }
};
