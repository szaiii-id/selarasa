<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Global sales channels (dine in, takeaway, aggregators, ...).
     *
     * The code is a permanent identifier: rows are soft-deleted and a code is
     * never reused, so historical prices keep pointing at a meaningful name.
     */
    public function up(): void
    {
        Schema::create('sales_channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->string('channel_type', 20)->default('direct');
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('sort_order');
        });

        DB::statement(
            "ALTER TABLE sales_channels ADD CONSTRAINT sales_channels_channel_type_check
             CHECK (channel_type IN ('direct', 'aggregator'))"
        );

        DB::statement(
            "ALTER TABLE sales_channels ADD CONSTRAINT sales_channels_code_format_check
             CHECK (code ~ '^[a-z0-9_]+$')"
        );

        DB::statement(
            'ALTER TABLE sales_channels ADD CONSTRAINT sales_channels_version_check
             CHECK (version >= 0)'
        );

        // Exactly one live default channel: the anchor used for auto-seeding
        // new variants and options. A soft-deleted default releases the slot.
        DB::statement(
            'CREATE UNIQUE INDEX sales_channels_single_default_unique
             ON sales_channels (is_default) WHERE is_default = true AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_channels');
    }
};
