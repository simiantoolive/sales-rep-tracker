<?php

namespace Database\Seeders;

use App\Models\SalesRep;
use Illuminate\Database\Seeder;

class SalesRepSeeder extends Seeder
{
    /**
     * Seed a small field team.
     */
    public function run(): void
    {
        $team = [
            ['name' => 'Nimal Perera', 'employee_code' => 'REP-0001'],
            ['name' => 'Ayesha Fernando', 'employee_code' => 'REP-0002'],
            ['name' => 'Kasun Silva', 'employee_code' => 'REP-0003'],
            ['name' => 'Fathima Rizvi', 'employee_code' => 'REP-0004'],
            ['name' => 'Ravi Kumar', 'employee_code' => 'REP-0005'],
        ];

        foreach ($team as $member) {
            SalesRep::factory()->create($member);
        }
    }
}
