<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per rep-day revision counter, bumped in the same transaction as every
     * upload that stores pings for that day.
     */
    public function up(): void
    {
        Schema::create('rep_day_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_rep_id')->constrained()->cascadeOnDelete();
            $table->date('tracked_on');
            $table->unsignedBigInteger('revision')->default(0);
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
        Schema::dropIfExists('rep_day_revisions');
    }
};
