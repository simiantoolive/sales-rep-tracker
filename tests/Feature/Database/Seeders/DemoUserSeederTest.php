<?php

namespace Tests\Feature\Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoUserSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_creates_one_admin_and_two_reps_with_example_test_emails(): void
    {
        $this->seed(DemoUserSeeder::class);

        $this->assertSame(1, User::query()->where('role', UserRole::Admin)->count());
        $this->assertSame(2, User::query()->where('role', UserRole::Rep)->count());
        User::all()->each(function (User $user): void {
            $this->assertStringEndsWith('@example.test', $user->email);
            $this->assertTrue(Hash::check(DemoUserSeeder::DEMO_PASSWORD, $user->password));
        });
    }

    public function test_demo_credentials_can_log_in(): void
    {
        $this->seed(DemoUserSeeder::class);

        $this->postJson(route('api.v1.auth.login'), [
            'email' => 'admin@example.test',
            'password' => DemoUserSeeder::DEMO_PASSWORD,
        ])->assertOk()->assertJsonPath('user.role', 'admin');
    }

    public function test_rerunning_does_not_duplicate_accounts(): void
    {
        $this->seed(DemoUserSeeder::class);
        $this->seed(DemoUserSeeder::class);

        $this->assertSame(3, User::query()->count());
    }

    public function test_rerunning_keeps_an_existing_accounts_password_and_role(): void
    {
        $existing = User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'my-own-password',
        ]);
        $rep = User::factory()->create(['email' => 'jordan.rep@example.test', 'password' => 'another-password']);

        $this->seed(DemoUserSeeder::class);

        $existing->refresh();
        $rep->refresh();
        $this->assertSame(UserRole::Rep, $existing->role);
        $this->assertTrue(Hash::check('my-own-password', $existing->password));
        $this->assertTrue(Hash::check('another-password', $rep->password));
        $this->assertSame(3, User::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedEnvironments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
        ];
    }

    #[DataProvider('blockedEnvironments')]
    public function test_refuses_to_run_outside_local_and_testing(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        try {
            (new DemoUserSeeder)->run();
            $this->fail('DemoUserSeeder ran in '.$environment);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("[{$environment}]", $exception->getMessage());
        }

        $this->assertSame(0, User::query()->count());
    }

    #[DataProvider('blockedEnvironments')]
    public function test_default_database_seeder_creates_no_demo_accounts_outside_local_and_testing(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();

        $this->assertSame(0, User::query()->count());
    }
}
