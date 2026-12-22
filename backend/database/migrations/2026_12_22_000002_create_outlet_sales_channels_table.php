<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-outlet channel configuration: whether the channel is open at the
     * outlet, the commission it charges, and the tax / service charge rates
     * that apply to prices sold there.
     *
     * Disabling a channel never deletes its prices; it only flips is_active.
     */
    public function up(): void
    {
        Schema::create('outlet_sales_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->boolean('is_active')->default(false);
            $table->decimal('commission_percent', 5, 2)->default(0);
            $table->decimal('tax_rate_percent', 5, 2)->default(0);
            $table->decimal('service_charge_rate_percent', 5, 2)->default(0);
            $table->boolean('tax_inclusive')->default(false);
            $table->boolean('service_charge_taxable')->default(true);
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['outlet_id', 'sales_channel_id']);
        });

        // A 100% commission would zero out net proceeds for every menu, so it
        // is rejected at the storage layer too.
        DB::statement(
            'ALTER TABLE outlet_sales_channels ADD CONSTRAINT outlet_sales_channels_commission_check
             CHECK (commission_percent >= 0 AND commission_percent < 100)'
        );

        DB::statement(
            'ALTER TABLE outlet_sales_channels ADD CONSTRAINT outlet_sales_channels_tax_rate_check
             CHECK (tax_rate_percent >= 0 AND tax_rate_percent <= 100)'
        );

        DB::statement(
            'ALTER TABLE outlet_sales_channels ADD CONSTRAINT outlet_sales_channels_service_charge_check
             CHECK (service_charge_rate_percent >= 0 AND service_charge_rate_percent <= 100)'
        );

        DB::statement(
            'ALTER TABLE outlet_sales_channels ADD CONSTRAINT outlet_sales_channels_version_check
             CHECK (version >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_sales_channels');
    }
};
