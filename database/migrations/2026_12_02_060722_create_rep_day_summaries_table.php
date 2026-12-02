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
        Schema::create('rep_day_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shift_id');
            $table->date('tracked_on');
            $table->integer('ping_count')->default(0);
            $table->decimal('distance_meters', 12, 2)->default(0);
            $table->timestampTz('first_ping_at')->nullable();
            $table->timestampTz('last_ping_at')->nullable();
            $table->text('track_polyline')->nullable();
            $table->boolean('is_stale')->default(true);
            $table->bigInteger('source_revision')->default(0);
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            // Enforce that the summary's user owns the referenced shift.
            $table->foreign(['shift_id', 'user_id'], 'rep_day_summaries_shift_owner_foreign')
                ->references(['id', 'user_id'])
                ->on('shifts')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->unique(['shift_id', 'tracked_on']);
            $table->index(['user_id', 'tracked_on']);
        });

        DB::statement('ALTER TABLE rep_day_summaries ADD CONSTRAINT rep_day_summaries_ping_count_non_negative CHECK (ping_count >= 0)');
        DB::statement('ALTER TABLE rep_day_summaries ADD CONSTRAINT rep_day_summaries_distance_non_negative CHECK (distance_meters >= 0)');
        DB::statement('ALTER TABLE rep_day_summaries ADD CONSTRAINT rep_day_summaries_source_revision_non_negative CHECK (source_revision >= 0)');
        DB::statement('ALTER TABLE rep_day_summaries ADD CONSTRAINT rep_day_summaries_ping_order CHECK (first_ping_at IS NULL OR last_ping_at IS NULL OR last_ping_at >= first_ping_at)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rep_day_summaries');
    }
};
