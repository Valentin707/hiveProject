<?php

namespace Tests\Feature\Middleware;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnsureUserCanAccessOAuthClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_without_clearance_is_blocked_and_critical_event_is_logged(): void
    {
        $operator = User::factory()->create();
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks OAuth',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $application = Application::factory()->create([
            'name' => 'HiveTasks',
            'oauth_client_id' => $client->id,
        ]);

        $this->actingAs($operator)
            ->get('/oauth/authorize?client_id='.$client->id)
            ->assertForbidden()
            ->assertViewIs('errors.403');

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $operator->id,
            'event_type' => 'oauth.denied',
            'severity' => 'critical',
            'metadata->application_id' => $application->id,
        ]);
    }

    public function test_role_downgrade_removes_oauth_clearance_on_the_next_request(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'password' => 'admin-password',
        ]);
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks OAuth',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $application = Application::factory()->create(['oauth_client_id' => $client->id]);

        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'admin-password',
        ])->assertRedirect('/');

        DB::table('users')->where('id', $admin->id)->update(['role' => User::ROLE_OPERATOR]);
        Auth::forgetGuards();

        $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://tasks.hive.test/auth/callback',
            'response_type' => 'code',
            'state' => 'downgraded-role',
        ]))->assertForbidden();

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $admin->id,
            'event_type' => 'oauth.denied',
            'severity' => 'critical',
            'metadata->application_id' => $application->id,
        ]);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_inactive_application_is_blocked_even_for_an_admin(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks OAuth',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $application = Application::factory()->create([
            'oauth_client_id' => $client->id,
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->get('/oauth/authorize?'.http_build_query([
                'client_id' => $client->id,
                'redirect_uri' => 'https://tasks.hive.test/auth/callback',
                'response_type' => 'code',
                'state' => 'inactive-application',
            ]))
            ->assertForbidden();

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $admin->id,
            'event_type' => 'oauth.denied',
            'severity' => 'critical',
            'metadata->application_id' => $application->id,
        ]);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }
}
