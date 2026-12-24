<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_outlets', function (Blueprint $table): void {
            $table->id();
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->uuid('assigned_by')->nullable();
            $table->foreign('assigned_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'outlet_id']);
            $table->index(['outlet_id', 'user_id']);
        });

        DB::statement('CREATE UNIQUE INDEX user_outlets_user_primary_unique ON user_outlets (user_id) WHERE is_primary = true');

        // Idempotent backfill: assign all non-admin users (incl. inactive) to OUTLET-01.
        $outletId = DB::table('outlets')->where('code', 'OUTLET-01')->value('id');

        if ($outletId !== null) {
            $userIds = DB::table('users')
                ->whereIn('role', ['manager', 'inventory', 'cashier'])
                ->pluck('id');

            foreach ($userIds as $userId) {
                DB::statement(
                    'INSERT INTO user_outlets (user_id, outlet_id, is_primary, created_at, updated_at) '
                    .'VALUES (?, ?, true, NOW(), NOW()) '
                    .'ON CONFLICT (user_id, outlet_id) DO NOTHING',
                    [$userId, $outletId]
                );
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS user_outlets_user_primary_unique');

        Schema::dropIfExists('user_outlets');
    }
};
