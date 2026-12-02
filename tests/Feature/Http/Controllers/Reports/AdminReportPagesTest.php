<?php

namespace Tests\Feature\Http\Controllers\Reports;

use App\Enums\UserRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AdminReportPagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_are_redirected_to_login_from_report_pages(): void
    {
        $this->get(route('reports.stops'))->assertRedirect(route('login'));
        $this->get(route('reports.zones'))->assertRedirect(route('login'));
    }

    public function test_rep_cannot_sign_in_or_access_report_pages(): void
    {
        $rep = User::factory()->create(['password' => 'rep-secret-pass']);

        $this->post(route('login.store'), [
            'email' => $rep->email,
            'password' => 'rep-secret-pass',
        ])->assertRedirect()
            ->assertSessionHasErrors('email');

        $this->assertGuest();

        // Even if authenticated via session, server-side authorization blocks report pages.
        $this->actingAs($rep)->get(route('reports.stops'))->assertForbidden();
        $this->actingAs($rep)->get(route('reports.zones'))->assertForbidden();
    }

    public function test_admin_can_login_navigate_both_reports_and_logout(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();

        $this->get(route('login'))->assertOk()->assertSee('Admin Sign In');

        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'demo-password-local-only',
        ])->assertRedirect(route('reports.stops'));

        $this->assertAuthenticatedAs($admin);

        // Stop Report page shows navigation to both reports, demo badge, and seeded stops.
        $this->get(route('reports.stops', ['date' => '2026-12-01']))
            ->assertOk()
            ->assertSee('Stop Report')
            ->assertSee('Zone Report')
            ->assertSee('Demo Data')
            ->assertSee('Stops (3)');

        // Zone Report page loads cleanly with the API endpoint URL.
        $this->get(route('reports.zones', ['date' => '2026-12-01']))
            ->assertOk()
            ->assertSee('Zone Report')
            ->assertSee(json_encode(route('api.v1.zones.visits')), false);

        // Stateful Sanctum session lets the browser call the Zone Report API directly.
        $this->withHeaders(['Referer' => 'http://127.0.0.1:8000/reports/zones'])
            ->getJson(route('api.v1.zones.visits', [
                'date' => '2026-12-01',
                'polygon' => json_encode([
                    [12.973, 77.593],
                    [12.973, 77.598],
                    [12.978, 77.598],
                    [12.978, 77.593],
                ]),
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'data.visitors');

        // Logout invalidates the session.
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }
}
