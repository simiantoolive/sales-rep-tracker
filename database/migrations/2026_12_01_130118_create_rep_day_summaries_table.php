<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per rep per business day, produced by the nightly processor.
     */
    public function up(): void
    {
        Schema::create('rep_day_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_rep_id')->constrained()->cascadeOnDelete();
            $table->date('tracked_on');
            $table->unsignedInteger('ping_count');
            $table->unsignedInteger('distance_meters');
            $table->timestamp('first_ping_at')->nullable();
            $table->timestamp('last_ping_at')->nullable();
            $table->longText('track_polyline');
            $table->boolean('is_stale')->default(false);
            $table->timestamp('processed_at');
            $table->timestamps();

            $table->unique(['sales_rep_id', 'tracked_on']);
            $table->index('tracked_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rep_day_summaries');
    }
};
