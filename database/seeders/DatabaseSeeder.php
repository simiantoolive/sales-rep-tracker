<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * In local and testing environments, seeds the complete demo dataset
     * (demo accounts, completed shifts, raw GPS readings, revisions,
     * summaries, and ordered segments) so `php artisan migrate --seed`
     * gives reviewers a ready-to-inspect dataset.
     *
     * In all other environments (such as production or staging), demo
     * seeding is skipped automatically.
     */
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            $this->call([
                DemoUserSeeder::class,
                DemoMovementSeeder::class,
            ]);
        }
    }
}
