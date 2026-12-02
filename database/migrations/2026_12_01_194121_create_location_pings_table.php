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
        Schema::create('location_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shift_id');
            $table->uuid('reading_id');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->timestampTz('recorded_at');
            $table->timestampTz('received_at');
            $table->double('accuracy_meters')->nullable();

            // The ping's user must own the referenced shift. This also enforces
            // that the shift exists, and blocks deleting a shift that has pings
            // or reassigning it to another user.
            $table->foreign(['shift_id', 'user_id'], 'location_pings_shift_owner_foreign')
                ->references(['id', 'user_id'])
                ->on('shifts')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            // A phone retry re-sends the same reading_id within the same shift.
            $table->unique(['shift_id', 'reading_id']);

            $table->index(['user_id', 'recorded_at']);
            $table->index(['shift_id', 'recorded_at']);
            $table->index('recorded_at');
        });

        DB::statement('ALTER TABLE location_pings ADD CONSTRAINT location_pings_latitude_range CHECK (latitude BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE location_pings ADD CONSTRAINT location_pings_longitude_range CHECK (longitude BETWEEN -180 AND 180)');
        DB::statement('ALTER TABLE location_pings ADD CONSTRAINT location_pings_accuracy_non_negative CHECK (accuracy_meters IS NULL OR accuracy_meters >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_pings');
    }
};
