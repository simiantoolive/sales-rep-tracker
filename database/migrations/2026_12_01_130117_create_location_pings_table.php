<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Raw, append-only GPS log. Every accepted ping is kept (zero data loss);
     * the unique key makes device retries idempotent.
     */
    public function up(): void
    {
        Schema::create('location_pings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_rep_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->float('accuracy_meters')->nullable();
            $table->float('speed_mps')->nullable();
            $table->timestamp('received_at')->useCurrent();

            $table->unique(['sales_rep_id', 'recorded_at']);
            $table->index(['recorded_at', 'latitude', 'longitude']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('location_pings');
    }
};
