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
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'started_at']);
        });

        // At most one active (not yet ended) shift per user, enforced by the database
        // so that concurrent "start" requests cannot both succeed.
        DB::statement('CREATE UNIQUE INDEX shifts_one_active_per_user ON shifts (user_id) WHERE ended_at IS NULL');

        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_ended_after_started CHECK (ended_at IS NULL OR ended_at >= started_at)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
