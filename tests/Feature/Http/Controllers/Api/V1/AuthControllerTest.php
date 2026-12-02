<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    public function test_valid_credentials_return_a_token_and_basic_user_details(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        $response = $this->login($user->email, self::PASSWORD);

        $response->assertOk()
            ->assertExactJsonStructure(['token', 'token_type', 'user' => ['id', 'name', 'email', 'role']])
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('user.role', 'rep');
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_returned_token_authenticates_subsequent_requests(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $token = $this->login($user->email, self::PASSWORD)->json('token');

        $this->withToken($token)->getJson(route('api.v1.auth.user'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_login_matches_email_case_insensitively(): void
    {
        $user = User::factory()->create(['email' => 'jo@example.test', 'password' => self::PASSWORD]);

        $this->login('  JO@Example.TEST ', self::PASSWORD)
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_admin_login_reports_admin_role(): void
    {
        $admin = User::factory()->admin()->create(['password' => self::PASSWORD]);

        $this->login($admin->email, self::PASSWORD)->assertOk()->assertJsonPath('user.role', 'admin');
    }

    public function test_wrong_password_returns_422_with_generic_message(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        $this->login($user->email, 'wrong-password')
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'These credentials do not match our records.',
                'errors' => ['email' => ['These credentials do not match our records.']],
            ]);
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_unknown_email_returns_the_same_response_as_a_wrong_password(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        $wrongPassword = $this->login($user->email, 'wrong-password');
        $unknownEmail = $this->login('nobody@example.test', 'wrong-password');

        $unknownEmail->assertUnprocessable();
        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_missing_credentials_return_422_validation_errors(): void
    {
        $this->postJson(route('api.v1.auth.login'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_returns_429_after_five_attempts_for_the_same_email(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->login($user->email, 'wrong-password')->assertUnprocessable();
        }

        $this->login($user->email, self::PASSWORD)
            ->assertTooManyRequests()
            ->assertExactJson(['message' => 'Too many login attempts. Please try again later.'])
            ->assertHeader('Retry-After');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_returns_429_after_twenty_attempts_from_one_ip_across_emails(): void
    {
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->login("user{$attempt}@example.test", 'wrong-password')->assertUnprocessable();
        }

        $this->login('another@example.test', 'wrong-password')->assertTooManyRequests();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function protectedRoutes(): array
    {
        return [
            'current user' => ['GET', 'api.v1.auth.user'],
            'logout' => ['POST', 'api.v1.auth.logout'],
            'admin users' => ['GET', 'api.v1.admin.users.index'],
        ];
    }

    #[DataProvider('protectedRoutes')]
    public function test_returns_401_when_no_token_is_provided(string $method, string $routeName): void
    {
        $this->json($method, route($routeName))
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    #[DataProvider('protectedRoutes')]
    public function test_returns_401_for_an_invalid_token(string $method, string $routeName): void
    {
        $this->withToken('1|not-a-real-token')->json($method, route($routeName))->assertUnauthorized();
    }

    public function test_returns_401_json_even_without_an_accept_header(): void
    {
        $this->get(route('api.v1.auth.user'))
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_current_user_endpoint_returns_the_token_owner(): void
    {
        User::factory()->create();
        $owner = User::factory()->create(['name' => 'Token Owner']);
        $token = $owner->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson(route('api.v1.auth.user'))
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $owner->id,
                'name' => 'Token Owner',
                'email' => $owner->email,
                'role' => 'rep',
            ]]);
    }

    public function test_logout_revokes_the_current_token_only(): void
    {
        $user = User::factory()->create();
        $currentToken = $user->createToken('phone')->plainTextToken;
        $otherToken = $user->createToken('tablet')->plainTextToken;

        $this->withToken($currentToken)->postJson(route('api.v1.auth.logout'))->assertNoContent();

        $this->assertSame(['tablet'], $user->tokens()->pluck('name')->all());
        $this->resetAuthentication();
        $this->withToken($currentToken)->getJson(route('api.v1.auth.user'))->assertUnauthorized();
        $this->resetAuthentication();
        $this->withToken($otherToken)->getJson(route('api.v1.auth.user'))->assertOk();
    }

    public function test_login_ignores_a_client_supplied_role(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);

        $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => self::PASSWORD,
            'role' => 'admin',
        ])->assertOk()->assertJsonPath('user.role', 'rep');

        $this->assertSame(UserRole::Rep, $user->fresh()->role);
    }

    public function test_public_registration_route_does_not_exist(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Mallory',
            'email' => 'mallory@example.test',
            'password' => self::PASSWORD,
            'role' => 'admin',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'mallory@example.test']);
    }

    public function test_responses_never_expose_the_password_hash(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $hash = $user->password;

        $login = $this->login($user->email, self::PASSWORD);
        $this->resetAuthentication();
        $me = $this->withToken($login->json('token'))->getJson(route('api.v1.auth.user'));

        foreach ([$login, $me] as $response) {
            $response->assertOk();
            $this->assertStringNotContainsString($hash, $response->getContent());
            $this->assertStringNotContainsString(self::PASSWORD, $response->getContent());
            $this->assertStringNotContainsString('password', $response->getContent());
            $this->assertStringNotContainsString('remember_token', $response->getContent());
        }
    }

    public function test_login_does_not_log_the_password_or_token(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        $this->login($user->email, 'wrong-password');
        $token = $this->login($user->email, self::PASSWORD)->json('token');

        $allLogOutput = implode("\n", $logged);
        $this->assertNotEmpty($token);
        $this->assertStringNotContainsString(self::PASSWORD, $allLogOutput);
        $this->assertStringNotContainsString('wrong-password', $allLogOutput);
        $this->assertStringNotContainsString($token, $allLogOutput);
    }

    private function login(string $email, string $password): TestResponse
    {
        return $this->postJson(route('api.v1.auth.login'), [
            'email' => $email,
            'password' => $password,
        ]);
    }

    /**
     * Forget the resolved guard so the next request authenticates from its own token.
     */
    private function resetAuthentication(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
