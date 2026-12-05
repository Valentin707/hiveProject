<?php

namespace Tests\Feature\Controllers;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_is_forbidden_from_user_management(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('users.index'))
            ->assertForbidden();
    }

    public function test_operator_is_forbidden_from_all_administration_actions(): void
    {
        $operator = User::factory()->create();
        $targetUser = User::factory()->create();
        $application = Application::factory()->create();
        $applicationInput = [
            'name' => 'HiveNode',
            'url' => 'https://node.hive.test',
            'health_check_url' => null,
            'description' => 'Registry authorization test',
            'sort_order' => 1,
            'is_active' => true,
            'oauth_client_id' => null,
        ];
        $userInput = [
            'name' => 'Unauthorized User',
            'email' => 'unauthorized@hive.test',
            'password' => 'long-test-password',
            'password_confirmation' => 'long-test-password',
            'role' => User::ROLE_OPERATOR,
        ];

        $actions = [
            ['get', route('users.index')],
            ['post', route('users.store'), $userInput],
            ['patch', route('users.role.update', $targetUser)],
            ['put', route('users.applications.update', $targetUser), ['application_ids' => []]],
            ['delete', route('users.destroy', $targetUser)],
            ['get', route('applications.index')],
            ['post', route('applications.store'), $applicationInput],
            ['put', route('applications.update', $application), $applicationInput],
            ['patch', route('applications.toggle', $application)],
            ['delete', route('applications.destroy', $application)],
            ['post', route('applications.rotate-secret', $application)],
            ['get', route('audit-logs.index')],
            ['delete', route('audit-logs.prune')],
        ];

        $this->actingAs($operator);

        foreach ($actions as $action) {
            $this->call($action[0], $action[1], $action[2] ?? [])->assertForbidden();
        }
    }

    public function test_admin_can_create_operator_with_application_clearance(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create();

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'New Operator',
                'email' => 'new.operator@hive.test',
                'password' => 'long-test-password',
                'password_confirmation' => 'long-test-password',
                'role' => User::ROLE_OPERATOR,
                'application_ids' => [$application->id],
            ])
            ->assertRedirect(route('users.index'));

        $operator = User::query()->where('email', 'new.operator@hive.test')->firstOrFail();
        $this->assertSame(User::ROLE_OPERATOR, $operator->role);
        $this->assertTrue(Hash::check('long-test-password', $operator->password));
        $this->assertDatabaseHas('application_user', [
            'user_id' => $operator->id,
            'application_id' => $application->id,
        ]);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $admin->id,
            'event_type' => 'admin.user_created',
            'severity' => 'warning',
        ]);
    }

    public function test_user_creation_rejects_duplicate_email_and_invalid_role(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $existingUser = User::factory()->create();

        $this->actingAs($admin)
            ->from(route('users.index'))
            ->post(route('users.store'), [
                'name' => 'Duplicate',
                'email' => $existingUser->email,
                'password' => 'long-test-password',
                'password_confirmation' => 'long-test-password',
                'role' => 'superuser',
            ])
            ->assertRedirect(route('users.index'))
            ->assertSessionHasErrors(['email', 'role']);

        $this->assertDatabaseCount('users', 2);
    }

    public function test_admin_can_toggle_another_users_role_but_cannot_change_own_role(): void
    {
        config()->set('session.driver', 'database');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $operator = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $client = $this->createClient();
        $token = $this->createToken($operator, $client);
        $sessionId = $this->createSession($operator);
        RefreshToken::query()->create([
            'id' => Str::uuid(),
            'access_token_id' => $token->id,
            'revoked' => false,
        ]);

        $this->actingAs($admin)
            ->patch(route('users.role.update', $operator))
            ->assertRedirect(route('users.index'));

        $this->assertSame(User::ROLE_OPERATOR, $operator->fresh()->role);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);

        $this->patch(route('users.role.update', $admin))->assertForbidden();
        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);
    }

    public function test_application_clearance_can_be_updated_only_for_operator_accounts(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $operator = User::factory()->create();
        $otherAdmin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create();

        $this->actingAs($admin)
            ->put(route('users.applications.update', $operator), ['application_ids' => [$application->id]])
            ->assertRedirect(route('users.index'));

        $this->assertTrue($operator->fresh()->applications()->whereKey($application->id)->exists());
        $this->put(route('users.applications.update', $otherAdmin), ['application_ids' => []])
            ->assertForbidden();
    }

    public function test_revoking_application_clearance_revokes_user_tokens_and_database_sessions(): void
    {
        config()->set('session.driver', 'database');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $operator = User::factory()->create();
        $application = Application::factory()->create();
        $operator->applications()->attach($application);
        $token = $this->createToken($operator, $this->createClient());
        RefreshToken::query()->create([
            'id' => Str::uuid(),
            'access_token_id' => $token->id,
            'revoked' => false,
        ]);
        $sessionId = $this->createSession($operator);

        $this->actingAs($admin)
            ->put(route('users.applications.update', $operator), ['application_ids' => []])
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
    }

    public function test_deleting_another_user_revokes_oauth_tokens_and_preserves_audit_event(): void
    {
        config()->set('session.driver', 'database');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $operator = User::factory()->create();
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks',
            'secret' => 'test-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $token = Token::query()->create([
            'id' => Str::uuid(),
            'user_id' => $operator->id,
            'client_id' => $client->id,
            'name' => 'Operator token',
            'scopes' => [],
            'revoked' => false,
        ]);
        RefreshToken::query()->create([
            'id' => Str::uuid(),
            'access_token_id' => $token->id,
            'revoked' => false,
        ]);
        $sessionId = $this->createSession($operator);

        $this->actingAs($admin)
            ->delete(route('users.destroy', $operator))
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseMissing('users', ['id' => $operator->id]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $admin->id,
            'event_type' => 'admin.user_deleted',
            'severity' => 'warning',
        ]);
    }

    public function test_admin_cannot_delete_self(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->delete(route('users.destroy', $admin))
            ->assertForbidden();

        $this->assertModelExists($admin);
    }

    public function test_role_downgrade_takes_effect_on_the_next_authenticated_request(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'password' => 'admin-password',
        ]);

        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'admin-password',
        ])->assertRedirect('/');

        DB::table('users')->where('id', $admin->id)->update(['role' => User::ROLE_OPERATOR]);
        Auth::forgetGuards();

        $this->get(route('users.index'))->assertForbidden();
    }

    private function createClient(): Client
    {
        return Client::query()->forceCreate([
            'name' => 'HiveTasks',
            'secret' => 'test-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
    }

    private function createToken(User $user, Client $client): Token
    {
        return Token::query()->create([
            'id' => Str::uuid(),
            'user_id' => $user->id,
            'client_id' => $client->id,
            'name' => 'Test token',
            'scopes' => [],
            'revoked' => false,
        ]);
    }

    private function createSession(User $user): string
    {
        $sessionId = Str::random(40);
        DB::table(config('session.table'))->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.20',
            'user_agent' => 'Security test session',
            'payload' => '{}',
            'last_activity' => now()->timestamp,
        ]);

        return $sessionId;
    }
}
