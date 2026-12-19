<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Physical outlets. Inventory balances are tracked per outlet, starting
     * with the single default outlet this migration creates.
     */
    public function up(): void
    {
        Schema::create('outlets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->string('timezone', 64)->default('Asia/Makassar');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('outlets')->updateOrInsert(
            ['code' => 'OUTLET-01'],
            [
                'name' => 'Outlet Utama',
                'timezone' => 'Asia/Makassar',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlets');
    }
};
