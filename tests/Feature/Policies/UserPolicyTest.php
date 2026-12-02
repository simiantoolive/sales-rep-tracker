<?php

namespace Tests\Feature\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UserPolicyTest extends TestCase
{
    /**
     * @return array<string, array{UserRole, bool}>
     */
    public static function roleMatrix(): array
    {
        return [
            'admin is allowed' => [UserRole::Admin, true],
            'rep is denied' => [UserRole::Rep, false],
        ];
    }

    #[DataProvider('roleMatrix')]
    public function test_only_admins_may_list_users(UserRole $role, bool $expected): void
    {
        $user = User::factory()->make(['role' => $role]);

        $this->assertSame($expected, Gate::forUser($user)->allows('viewAny', User::class));
    }

    #[DataProvider('roleMatrix')]
    public function test_only_admins_pass_the_admin_gate(UserRole $role, bool $expected): void
    {
        $user = User::factory()->make(['role' => $role]);

        $this->assertSame($expected, Gate::forUser($user)->allows('admin'));
    }
}
