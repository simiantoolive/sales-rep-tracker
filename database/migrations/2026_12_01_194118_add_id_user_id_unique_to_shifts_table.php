<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the (id, user_id) unique key that location_pings' composite foreign
     * key references, so a ping's user must be its shift's owner.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_id_user_id_unique UNIQUE (id, user_id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE shifts DROP CONSTRAINT IF EXISTS shifts_id_user_id_unique');
    }
};
