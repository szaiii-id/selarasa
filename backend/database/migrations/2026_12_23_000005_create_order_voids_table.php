<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Void audit trail: one row per voided order, holding the client
     * Idempotency-Key so a replay can be told apart from a second void.
     *
     * `orders` stays immutable (the trigger only allows the voided state
     * transition), so the key cannot live on the order row itself.
     */
    public function up(): void
    {
        if (Schema::hasTable('order_voids')) {
            return;
        }

        Schema::create('order_voids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->foreignUuid('voided_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->unsignedInteger('expected_version');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_voids');
    }
};
