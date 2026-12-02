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
        Schema::create('rep_day_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shift_id');
            $table->date('tracked_on');
            $table->bigInteger('revision')->default(0);
            $table->timestampsTz();

            // Enforce that the revision's user owns the referenced shift.
            $table->foreign(['shift_id', 'user_id'], 'rep_day_revisions_shift_owner_foreign')
                ->references(['id', 'user_id'])
                ->on('shifts')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->unique(['shift_id', 'tracked_on']);
            $table->index(['user_id', 'tracked_on']);
        });

        DB::statement('ALTER TABLE rep_day_revisions ADD CONSTRAINT rep_day_revisions_revision_non_negative CHECK (revision >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rep_day_revisions');
    }
};
