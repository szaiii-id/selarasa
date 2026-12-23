<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-outlet, per-business-date bill number sequence
     * (PRD-SR-OBL-001), mirroring outlet_order_sequences.
     */
    public function up(): void
    {
        Schema::create('outlet_open_bill_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->date('business_date');
            $table->integer('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['outlet_id', 'business_date']);
        });

        DB::statement(
            'ALTER TABLE outlet_open_bill_sequences ADD CONSTRAINT outlet_open_bill_sequences_last_sequence_check CHECK (last_sequence >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_open_bill_sequences');
    }
};
