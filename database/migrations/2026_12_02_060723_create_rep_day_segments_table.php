<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rep_day_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rep_day_summary_id')->constrained()->cascadeOnDelete();
            $table->integer('sequence');
            $table->string('type', 16);
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at');
            $table->integer('duration_seconds');
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->decimal('distance_meters', 12, 2)->default(0);
            $table->integer('point_count');
            $table->text('path_polyline')->nullable();
            $table->timestampsTz();

            $table->unique(['rep_day_summary_id', 'sequence']);
        });

        DB::statement("ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_type_check CHECK (type IN ('stop', 'move'))");
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_ended_after_started CHECK (ended_at >= started_at)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_latitude_range CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_longitude_range CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_sequence_non_negative CHECK (sequence >= 0)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_duration_non_negative CHECK (duration_seconds >= 0)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_distance_non_negative CHECK (distance_meters >= 0)');
        DB::statement('ALTER TABLE rep_day_segments ADD CONSTRAINT rep_day_segments_point_count_non_negative CHECK (point_count >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rep_day_segments');
    }
};
