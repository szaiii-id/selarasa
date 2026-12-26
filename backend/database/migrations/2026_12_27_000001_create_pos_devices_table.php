<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registered POS devices that own an offline outbox (PRD-SR-OFF-001).
     */
    public function up(): void
    {
        Schema::create('pos_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->uuid('device_uuid')->unique();
            $table->string('device_code', 8);
            $table->string('label', 100);
            $table->boolean('is_active')->default(true);
            $table->string('last_catalog_version', 64)->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->foreignUuid('registered_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('deactivated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestamps();

            $table->unique(['outlet_id', 'device_code'], 'pos_devices_outlet_code_unique');
            $table->index(['outlet_id', 'is_active']);
        });

        DB::statement(
            'ALTER TABLE pos_devices ADD CONSTRAINT pos_devices_code_not_blank_check
             CHECK (length(btrim(device_code)) > 0)'
        );
        DB::statement(
            'ALTER TABLE pos_devices ADD CONSTRAINT pos_devices_label_not_blank_check
             CHECK (length(btrim(label)) > 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_devices');
    }
};
