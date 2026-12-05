<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class OAuthLoginRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_resumes_a_first_party_oauth_authorization_request(): void
    {
        config()->set('session.driver', 'database');

        $user = User::factory()->create([
            'email' => 'operator@hive.test',
            'password' => 'secret-password',
        ]);

        $client = Client::query()->create([
            'name' => 'HiveTasks',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);

        $authorizationUrl = '/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => 'https://tasks.hive.test/auth/callback',
            'response_type' => 'code',
            'state' => 'hivetasks-auth-state',
        ]);

        $this->get($authorizationUrl)
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', url($authorizationUrl));

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect(url($authorizationUrl));

        $authorizationResponse = $this->get($authorizationUrl);
        $callbackUrl = $authorizationResponse->headers->get('Location');

        $this->assertStringStartsWith('https://tasks.hive.test/auth/callback?', $callbackUrl);

        parse_str((string) parse_url($callbackUrl, PHP_URL_QUERY), $callbackParameters);

        $this->assertSame('hivetasks-auth-state', $callbackParameters['state'] ?? null);
        $this->assertNotEmpty($callbackParameters['code'] ?? null);
    }

    public function test_two_factor_login_resumes_the_original_oauth_authorization_request(): void
    {
        config()->set('session.driver', 'database');
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = User::factory()->create([
            'email' => 'two-factor@hive.test',
            'password' => 'secret-password',
            'two_factor_method' => 'totp',
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ]);
        $client = Client::query()->create([
            'name' => 'HiveTasks',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $authorizationUrl = '/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => 'https://tasks.hive.test/auth/callback',
            'response_type' => 'code',
            'state' => 'two-factor-state',
        ]);

        $this->get($authorizationUrl)->assertRedirect(route('login'));
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->post(route('two-factor.verify'), [
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertRedirect(url($authorizationUrl));

        $authorizationResponse = $this->get($authorizationUrl);
        $callbackUrl = $authorizationResponse->headers->get('Location');
        $this->assertStringStartsWith('https://tasks.hive.test/auth/callback?', $callbackUrl);
        parse_str((string) parse_url($callbackUrl, PHP_URL_QUERY), $callbackParameters);
        $this->assertSame('two-factor-state', $callbackParameters['state'] ?? null);
        $this->assertNotEmpty($callbackParameters['code'] ?? null);
    }

    public function test_direct_authorize_request_cannot_bypass_pending_two_factor_challenge(): void
    {
        config()->set('session.driver', 'database');
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = User::factory()->create([
            'email' => 'pending-2fa@hive.test',
            'password' => 'secret-password',
            'two_factor_method' => 'totp',
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ]);
        $client = $this->createClient();
        $authorizationUrl = $this->authorizationUrl($client);

        $this->get($authorizationUrl)->assertRedirect(route('login'));
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect(route('two-factor.challenge'));

        $bypassResponse = $this->get($authorizationUrl);

        $bypassResponse->assertRedirect(route('login'));
        $this->assertGuest();
        $bypassResponse->assertSessionHas('two_factor.user_id', $user->id);
        $this->assertDatabaseCount('oauth_auth_codes', 0);

        $this->post(route('two-factor.verify'), [
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertRedirect(url($authorizationUrl));

        $this->get($authorizationUrl)
            ->assertRedirect();
        $this->assertDatabaseCount('oauth_auth_codes', 1);
    }

    public function test_revoked_oauth_client_cannot_receive_an_authorization_code(): void
    {
        $operator = User::factory()->create();
        $client = $this->createClient(revoked: true);
        $application = Application::factory()->create(['oauth_client_id' => $client->id]);
        $operator->applications()->attach($application);

        $response = $this->actingAs($operator)->get($this->authorizationUrl($client));

        $response->assertUnauthorized();
        $this->assertDatabaseCount('oauth_auth_codes', 0);
        $this->assertStringNotContainsString('code=', (string) $response->headers->get('Location'));
    }

    public function test_oauth_authorization_rejects_an_undeclared_scope(): void
    {
        $operator = User::factory()->create();
        $client = $this->createClient();
        $authorizationUrl = $this->authorizationUrl($client).'&scope=admin';

        $response = $this->actingAs($operator)->get($authorizationUrl);

        $response->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $errorParameters);
        $this->assertSame('invalid_scope', $errorParameters['error'] ?? null);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_oauth_authorization_page_has_clickjacking_protection(): void
    {
        $operator = User::factory()->create();
        $client = $this->createClient();

        $this->actingAs($operator)
            ->get($this->authorizationUrl($client).'&prompt=consent')
            ->assertOk()
            ->assertViewIs('auth.oauth.authorize')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    private function createClient(bool $revoked = false): Client
    {
        return Client::query()->create([
            'name' => 'HiveTasks',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => $revoked,
        ]);
    }

    private function authorizationUrl(Client $client): string
    {
        return '/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://tasks.hive.test/auth/callback',
            'response_type' => 'code',
            'state' => 'security-test-state',
        ]);
    }
}
