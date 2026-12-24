<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table): void {
            $table->text('address')->nullable()->after('timezone');
            $table->string('phone', 32)->nullable()->after('address');
            $table->integer('version')->default(0)->after('is_active');
        });

        DB::statement('ALTER TABLE outlets ADD CONSTRAINT outlets_version_check CHECK (version >= 0)');

        DB::statement('UPDATE outlets SET version = 0 WHERE version IS NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE outlets DROP CONSTRAINT IF EXISTS outlets_version_check');

        Schema::table('outlets', function (Blueprint $table): void {
            $table->dropColumn(['address', 'phone', 'version']);
        });
    }
};
