<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Managers (users) own a team of reps; device identity moves to the devices table.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_manager')->default(false)->after('email');
        });

        Schema::table('sales_reps', function (Blueprint $table) {
            $table->foreignId('manager_id')->nullable()->after('employee_code')->constrained('users')->nullOnDelete();
        });

        Schema::table('sales_reps', function (Blueprint $table) {
            $table->dropUnique(['device_id']);
        });

        Schema::table('sales_reps', function (Blueprint $table) {
            $table->dropColumn('device_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales_reps', function (Blueprint $table) {
            $table->string('device_id', 64)->nullable()->unique();
        });

        Schema::table('sales_reps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manager_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_manager');
        });
    }
};
