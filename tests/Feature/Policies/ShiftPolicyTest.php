<?php

namespace Tests\Feature\Policies;

use App\Enums\UserRole;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShiftPolicyTest extends TestCase
{
    /**
     * @return array<string, array{string, UserRole, bool}>
     */
    public static function abilityMatrix(): array
    {
        return [
            'rep may start' => ['start', UserRole::Rep, true],
            'admin may not start' => ['start', UserRole::Admin, false],
            'rep may end' => ['end', UserRole::Rep, true],
            'admin may not end' => ['end', UserRole::Admin, false],
        ];
    }

    #[DataProvider('abilityMatrix')]
    public function test_only_reps_may_start_or_end_shifts(string $ability, UserRole $role, bool $expected): void
    {
        $user = User::factory()->make(['role' => $role]);

        $this->assertSame($expected, Gate::forUser($user)->allows($ability, Shift::class));
    }
}
