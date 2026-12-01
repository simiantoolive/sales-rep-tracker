<?php

namespace App\Console\Commands;

use App\Models\SalesRep;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('tracking:create-manager {email} {--name= : Display name} {--assign=* : Employee codes of reps to put on this manager\'s team}')]
#[Description('Create (or promote) a manager account; a random password is generated and printed once')]
class CreateManager extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $password = Str::password(20);

        $manager = User::query()->updateOrCreate(
            ['email' => $this->argument('email')],
            [
                'name' => $this->option('name') ?? Str::before($this->argument('email'), '@'),
                'password' => $password,
                'is_manager' => true,
            ],
        );

        $assignedCount = $this->option('assign') === []
            ? 0
            : SalesRep::query()->whereIn('employee_code', $this->option('assign'))->update(['manager_id' => $manager->id]);

        $this->components->info("Manager {$manager->email} is ready; {$assignedCount} rep(s) assigned.");
        $this->line('Password (shown once):');
        $this->line($password);

        return self::SUCCESS;
    }
}
