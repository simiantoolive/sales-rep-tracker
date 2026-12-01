<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tracking:issue-manager-token {email} {--name=reports-api : Token label}')]
#[Description('Issue a read-only reports API token for a manager')]
class IssueManagerToken extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $manager = User::query()->where('email', $this->argument('email'))->where('is_manager', true)->first();

        if ($manager === null) {
            $this->components->error('No manager has that email address.');

            return self::FAILURE;
        }

        $token = $manager->createToken($this->option('name'), [User::ABILITY_READ_REPORTS]);

        $this->components->info("Reports token issued for {$manager->email}.");
        $this->line('Token (shown once):');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
