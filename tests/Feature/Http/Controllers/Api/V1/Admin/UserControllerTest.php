<?php

namespace Tests\Feature\Http\Controllers\Api\V1\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_list_users_without_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        $rep = User::factory()->create();
        Sanctum::actingAs($admin);

        $response = $this->getJson(route('api.v1.admin.users.index'));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $admin->id)
            ->assertJsonPath('data.0.role', 'admin')
            ->assertJsonPath('data.1.id', $rep->id)
            ->assertJsonPath('data.1.role', 'rep');
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_returns_403_for_a_rep_with_a_valid_token(): void
    {
        $rep = User::factory()->create();
        $token = $rep->createToken('phone')->plainTextToken;

        $this->withToken($token)->getJson(route('api.v1.admin.users.index'))
            ->assertForbidden();
    }

    public function test_returns_403_for_a_rep_even_with_a_wildcard_ability_token(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson(route('api.v1.admin.users.index'))->assertForbidden();
    }

    public function test_rep_cannot_elevate_role_through_the_request(): void
    {
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->getJson(route('api.v1.admin.users.index').'?role=admin', ['X-Role' => 'admin'])
            ->assertForbidden();

        $this->assertFalse($rep->fresh()->isAdmin());
    }
}
