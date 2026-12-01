<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database with a demo field team and two days of tracks.
     */
    public function run(): void
    {
        $this->call([
            SalesRepSeeder::class,
            DemoLocationSeeder::class,
        ]);
    }
}
