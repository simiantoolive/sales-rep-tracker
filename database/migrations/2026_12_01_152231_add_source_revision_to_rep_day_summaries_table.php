<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace the boolean stale flag with the revision the summary was built from.
     * Existing summaries get revision 0 and are re-validated against rep_day_revisions.
     */
    public function up(): void
    {
        Schema::table('rep_day_summaries', function (Blueprint $table) {
            $table->unsignedBigInteger('source_revision')->default(0)->after('track_polyline');
        });

        Schema::table('rep_day_summaries', function (Blueprint $table) {
            $table->dropColumn('is_stale');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rep_day_summaries', function (Blueprint $table) {
            $table->boolean('is_stale')->default(true)->after('track_polyline');
        });

        Schema::table('rep_day_summaries', function (Blueprint $table) {
            $table->dropColumn('source_revision');
        });
    }
};
