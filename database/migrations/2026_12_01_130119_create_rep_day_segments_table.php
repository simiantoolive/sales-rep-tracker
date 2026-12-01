<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stops and movements that make up a processed rep day.
     */
    public function up(): void
    {
        Schema::create('rep_day_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rep_day_summary_id')->constrained()->cascadeOnDelete();
            $table->string('type', 8);
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedInteger('duration_seconds');
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedInteger('distance_meters')->default(0);
            $table->unsignedInteger('point_count');
            $table->text('path_polyline')->nullable();

            $table->index(['rep_day_summary_id', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rep_day_segments');
    }
};
