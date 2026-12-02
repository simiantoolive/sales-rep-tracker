<?php

namespace Tests\Feature\Models;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_new_users_default_to_the_rep_role(): void
    {
        $user = User::create([
            'name' => 'New Person',
            'email' => 'new.person@example.test',
            'password' => 'a-secret-password',
        ]);

        $this->assertSame(UserRole::Rep, $user->fresh()->role);
    }

    public function test_database_defaults_role_to_rep_when_omitted(): void
    {
        DB::table('users')->insert([
            'name' => 'Raw Insert',
            'email' => 'raw@example.test',
            'password' => Hash::make('a-secret-password'),
        ]);

        $this->assertSame('rep', DB::table('users')->where('email', 'raw@example.test')->value('role'));
    }

    public function test_role_cannot_be_mass_assigned(): void
    {
        $user = User::create([
            'name' => 'Sneaky',
            'email' => 'sneaky@example.test',
            'password' => 'a-secret-password',
            'role' => 'admin',
        ]);

        $this->assertSame(UserRole::Rep, $user->fresh()->role);
    }

    public function test_database_rejects_unknown_roles(): void
    {
        $this->expectException(QueryException::class);

        DB::table('users')->insert([
            'name' => 'Bad Role',
            'email' => 'manager@example.test',
            'password' => Hash::make('a-secret-password'),
            'role' => 'manager',
        ]);
    }

    public function test_password_is_stored_as_a_hash(): void
    {
        $user = User::factory()->create(['password' => 'plain-text-secret']);

        $stored = DB::table('users')->where('id', $user->id)->value('password');

        $this->assertNotSame('plain-text-secret', $stored);
        $this->assertTrue(Hash::check('plain-text-secret', $stored));
    }

    public function test_serialization_hides_password_and_remember_token(): void
    {
        $user = User::factory()->make();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }
}
