<?php

namespace Database\Seeders;

use App\Models\SalesRep;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class SalesRepSeeder extends Seeder
{
    public const DEMO_MANAGER_EMAIL = 'manager@example.com';

    /**
     * Seed a demo manager and their field team.
     *
     * The manager password comes from DEMO_MANAGER_PASSWORD in .env (never
     * committed); when it is empty a random password is generated and printed.
     */
    public function run(): void
    {
        $password = config('tracking.demo_manager_password') ?: Str::password(16, symbols: false);

        $manager = User::query()->updateOrCreate(
            ['email' => self::DEMO_MANAGER_EMAIL],
            ['name' => 'Demo Manager', 'password' => $password, 'is_manager' => true],
        );

        if (! config('tracking.demo_manager_password')) {
            $this->command?->warn('Demo manager '.self::DEMO_MANAGER_EMAIL." password (shown once): {$password}");
        }

        $team = [
            ['name' => 'Nimal Perera', 'employee_code' => 'REP-0001'],
            ['name' => 'Ayesha Fernando', 'employee_code' => 'REP-0002'],
            ['name' => 'Kasun Silva', 'employee_code' => 'REP-0003'],
            ['name' => 'Fathima Rizvi', 'employee_code' => 'REP-0004'],
            ['name' => 'Ravi Kumar', 'employee_code' => 'REP-0005'],
        ];

        foreach ($team as $member) {
            SalesRep::factory()->managedBy($manager)->create($member);
        }
    }
}
