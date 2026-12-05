<?php

namespace Tests\Feature\Controllers;

use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\TestCase;

class SettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_shows_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertViewIs('settings')
            ->assertViewHas('user', $user);
    }

    public function test_every_settings_action_requires_authentication(): void
    {
        $actions = [
            ['get', route('settings.index')],
            ['patch', route('settings.profile.update')],
            ['put', route('settings.password.update')],
            ['delete', route('settings.tokens.revoke', 'missing-token')],
            ['post', route('settings.2fa.enable')],
            ['post', route('settings.2fa.confirm')],
            ['post', route('settings.2fa.recovery-codes')],
            ['post', route('settings.2fa.disable')],
        ];

        foreach ($actions as [$method, $url]) {
            $this->call($method, $url)->assertRedirect(route('login'));
        }
    }

    public function test_user_only_sees_their_own_security_logs(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $ownLog = $user->securityLogs()->create([
            'event_type' => 'auth.login',
            'severity' => 'info',
            'description' => 'Own security event.',
            'created_at' => now(),
        ]);
        $otherLog = $otherUser->securityLogs()->create([
            'event_type' => 'auth.login',
            'severity' => 'info',
            'description' => 'Other security event.',
            'created_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertViewHas('securityLogs', fn ($logs): bool => $logs->count() === 1 && $logs->first()->is($ownLog));

        $this->assertModelExists($otherLog);
    }

    public function test_profile_can_be_updated_and_duplicate_email_is_rejected(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $this->actingAs($user)
            ->patch(route('settings.profile.update'), [
                'name' => 'Updated Operator',
                'email' => $user->email,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Updated Operator',
            'email' => $user->email,
        ]);

        $this->patch(route('settings.profile.update'), [
            'name' => 'Updated Operator',
            'email' => 'updated.operator@hive.test',
        ])->assertSessionHasErrors('current_password');

        $this->patch(route('settings.profile.update'), [
            'name' => 'Updated Operator',
            'email' => 'updated.operator@hive.test',
            'current_password' => 'password',
        ])->assertRedirect();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'updated.operator@hive.test',
        ]);

        $this->patch(route('settings.profile.update'), [
            'name' => 'Another Name',
            'email' => $otherUser->email,
            'current_password' => 'password',
        ])->assertSessionHasErrors('email');
    }

    public function test_password_update_requires_current_password_and_confirmation(): void
    {
        config()->set('session.driver', 'database');

        $user = User::factory()->create(['password' => 'current-password']);
        $token = $this->createToken($user, $this->createClient());
        RefreshToken::query()->create([
            'id' => Str::uuid(),
            'access_token_id' => $token->id,
            'revoked' => false,
        ]);
        $otherSessionId = Str::random(40);
        DB::table(config('session.table'))->insert([
            'id' => $otherSessionId,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.21',
            'user_agent' => 'Other browser session',
            'payload' => '{}',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-long-password',
                'password_confirmation' => 'new-long-password',
            ])->assertSessionHasErrors('current_password');

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => false]);
        $this->assertDatabaseHas('sessions', ['id' => $otherSessionId]);

        $this->put(route('settings.password.update'), [
            'current_password' => 'current-password',
            'password' => 'new-long-password',
            'password_confirmation' => 'new-long-password',
        ])->assertRedirect(route('login'));

        $this->assertTrue(password_verify('new-long-password', $user->fresh()->password));
        $this->assertGuest();
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseMissing('sessions', ['id' => $otherSessionId]);
    }

    public function test_user_can_revoke_owned_oauth_token_and_its_refresh_token(): void
    {
        $user = User::factory()->create();
        $client = $this->createClient();
        $token = $this->createToken($user, $client);
        RefreshToken::query()->create([
            'id' => Str::uuid(),
            'access_token_id' => $token->id,
            'revoked' => false,
        ]);

        $this->actingAs($user)
            ->delete(route('settings.tokens.revoke', $token->id))
            ->assertRedirect();

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $token->id, 'revoked' => true]);
    }

    public function test_user_cannot_revoke_another_users_oauth_token(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $token = $this->createToken($otherUser, $this->createClient());

        $this->actingAs($user)
            ->delete(route('settings.tokens.revoke', $token->id))
            ->assertNotFound();

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => false]);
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
            'expires_at' => now()->addHour(),
        ]);
    }
}
