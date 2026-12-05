<?php

namespace Tests\Feature\Controllers;

use App\Mail\TwoFactorCodeMail;
use App\Models\Passport\Client;
use App\Models\User;
use App\Services\TwoFactorEmailCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use RuntimeException;
use Tests\TestCase;

class LoginControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_renders(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertViewIs('auth.login');
    }

    public function test_invalid_credentials_return_error_and_write_security_log(): void
    {
        $user = User::factory()->create();
        $genericMessage = 'The supplied credentials could not be verified.';

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ])->assertSessionHasErrors(['email' => $genericMessage]);

        $this->flushSession();

        $this->post(route('login.store'), [
            'email' => 'unknown.operator@hive.test',
            'password' => 'incorrect-password',
        ])->assertSessionHasErrors(['email' => $genericMessage]);

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'auth.failed',
            'severity' => 'warning',
        ]);
    }

    public function test_valid_credentials_authenticate_and_log_sign_in(): void
    {
        $user = User::factory()->create(['password' => 'valid-password']);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'valid-password',
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'auth.login',
            'severity' => 'info',
        ]);
    }

    public function test_email_two_factor_login_creates_pending_challenge_without_authenticating(): void
    {
        Mail::fake();
        $user = User::factory()->create([
            'password' => 'valid-password',
            'two_factor_method' => 'email',
            'two_factor_confirmed_at' => now(),
        ]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'valid-password',
        ]);

        $response->assertRedirect(route('two-factor.challenge'))
            ->assertSessionHas('two_factor.user_id', $user->id);

        $this->assertGuest();
        Mail::assertSent(TwoFactorCodeMail::class, fn (TwoFactorCodeMail $mail): bool => $mail->hasTo($user->email));
    }

    public function test_email_delivery_failure_clears_pending_login_challenge(): void
    {
        $user = User::factory()->create([
            'password' => 'valid-password',
            'two_factor_method' => 'email',
            'two_factor_confirmed_at' => now(),
        ]);
        $this->mock(TwoFactorEmailCode::class)
            ->shouldReceive('send')
            ->once()
            ->withArgs(fn (User $candidate, string $purpose): bool => $candidate->is($user) && $purpose === 'login')
            ->andThrow(new RuntimeException('Mail transport unavailable.'));

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'valid-password',
        ])->assertSessionHasErrors('email')
            ->assertSessionMissing('two_factor.user_id');

        $this->assertGuest();
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_sixth_login_attempt_returns_styled_rate_limit_response_and_logs_warning(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'incorrect-password',
            ])->assertSessionHasErrors('email');
        }

        $otherUser = User::factory()->create();
        $this->post(route('login.store'), [
            'email' => $otherUser->email,
            'password' => 'incorrect-password',
        ])->assertSessionHasErrors('email');

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ]);

        $response->assertTooManyRequests()
            ->assertViewIs('errors.429')
            ->assertSee('Retry in')
            ->assertHeader('Retry-After');

        $this->assertDatabaseHas('security_logs', [
            'user_id' => null,
            'event_type' => 'auth.rate_limited',
            'severity' => 'warning',
        ]);
    }

    public function test_logout_revokes_all_user_oauth_tokens_and_refresh_tokens(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks',
            'secret' => 'hashed-client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $userToken = $this->createToken($user, $client);
        $secondUserToken = $this->createToken($user, $client);
        $otherUserToken = $this->createToken($otherUser, $client);
        foreach ([$userToken, $secondUserToken, $otherUserToken] as $token) {
            RefreshToken::query()->create([
                'id' => Str::uuid(),
                'access_token_id' => $token->id,
                'revoked' => false,
            ]);
        }

        $this->actingAs($user)
            ->withSession(['logout_marker' => 'discard me'])
            ->post(route('logout'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('logout_marker');

        $this->assertGuest();
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $userToken->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $secondUserToken->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $otherUserToken->id, 'revoked' => false]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $userToken->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $secondUserToken->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $otherUserToken->id, 'revoked' => false]);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'auth.global_logout',
            'severity' => 'info',
        ]);
    }

    public function test_global_logout_does_not_query_the_sessions_table_for_a_non_database_driver(): void
    {
        config()->set('session.driver', 'file');
        config()->set('session.table', 'missing_sessions_table');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_global_logout_invalidates_other_database_backed_user_sessions(): void
    {
        config()->set('session.driver', 'database');

        $user = User::factory()->create();
        $otherSessionId = Str::random(40);
        DB::table(config('session.table'))->insert([
            'id' => $otherSessionId,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.10',
            'user_agent' => 'Other browser session',
            'payload' => '{}',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing(config('session.table'), ['id' => $otherSessionId]);
        $this->assertDatabaseMissing(config('session.table'), ['user_id' => $user->id]);
        $this->assertGuest();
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
}
