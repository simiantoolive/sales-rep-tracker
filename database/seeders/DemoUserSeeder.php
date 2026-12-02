<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * DEVELOPMENT-ONLY demo accounts. Not called by DatabaseSeeder.
 *
 * Run explicitly:  php artisan db:seed --class=DemoUserSeeder
 *
 * Re-running is safe: accounts whose e-mail already exists are left exactly
 * as they are (password and role are never overwritten or promoted).
 */
class DemoUserSeeder extends Seeder
{
    /**
     * Shared password for every demo account. Local development only.
     */
    public const DEMO_PASSWORD = 'demo-password-local-only';

    /**
     * Environments in which the demo seeder may run.
     *
     * @var list<string>
     */
    private const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    /**
     * The fictional demo accounts.
     *
     * @var list<array{name: string, email: string, role: UserRole}>
     */
    public const USERS = [
        ['name' => 'Avery Quinn', 'email' => 'admin@example.test', 'role' => UserRole::Admin],
        ['name' => 'Jordan Pike', 'email' => 'jordan.rep@example.test', 'role' => UserRole::Rep],
        ['name' => 'Casey Lund', 'email' => 'casey.rep@example.test', 'role' => UserRole::Rep],
    ];

    /**
     * Seed the demo accounts.
     */
    public function run(): void
    {
        $environment = app()->environment();

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException(
                "DemoUserSeeder is development-only and refuses to run in the [{$environment}] environment."
            );
        }

        foreach (self::USERS as $demoUser) {
            if (User::query()->where('email', $demoUser['email'])->exists()) {
                $this->command?->line("Skipped existing account {$demoUser['email']}");

                continue;
            }

            $user = new User;
            $user->forceFill([
                'name' => $demoUser['name'],
                'email' => $demoUser['email'],
                'password' => self::DEMO_PASSWORD,
                'role' => $demoUser['role'],
                'email_verified_at' => now(),
            ])->save();

            $this->command?->line("Created {$demoUser['role']->value} account {$demoUser['email']}");
        }
    }
}
