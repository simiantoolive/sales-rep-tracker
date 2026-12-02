<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add optional speed_mps (non-negative) and broaden reading_id uniqueness
     * from per-shift to per-user so retries cannot duplicate a reading across shifts.
     */
    public function up(): void
    {
        Schema::table('location_pings', function (Blueprint $table) {
            $table->double('speed_mps')->nullable();
            $table->dropUnique(['shift_id', 'reading_id']);
            $table->unique(['user_id', 'reading_id']);
        });

        DB::statement('ALTER TABLE location_pings ADD CONSTRAINT location_pings_speed_non_negative CHECK (speed_mps IS NULL OR speed_mps >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE location_pings DROP CONSTRAINT IF EXISTS location_pings_speed_non_negative');

        Schema::table('location_pings', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'reading_id']);
            $table->unique(['shift_id', 'reading_id']);
            $table->dropColumn('speed_mps');
        });
    }
};
