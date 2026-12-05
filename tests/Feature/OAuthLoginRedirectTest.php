<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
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

        $client = Client::query()->forceCreate([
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
        $client = Client::query()->forceCreate([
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
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_public_authorization_code_clients_require_s256_pkce(): void
    {
        $operator = User::factory()->create();
        $client = $this->createClient(secret: null);
        $authorizationUrl = $this->authorizationUrl($client);

        $this->actingAs($operator)->get($authorizationUrl)->assertBadRequest();

        $plainChallengeUrl = $authorizationUrl.'&'.http_build_query([
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'plain',
        ]);

        $this->get($plainChallengeUrl)->assertBadRequest();

        $s256Challenge = rtrim(strtr(
            base64_encode(hash('sha256', 'a sufficiently long code verifier for this test', true)),
            '+/',
            '-_',
        ), '=');
        $s256ChallengeUrl = $authorizationUrl.'&'.http_build_query([
            'code_challenge' => $s256Challenge,
            'code_challenge_method' => 'S256',
        ]);

        $this->get($s256ChallengeUrl)->assertRedirect();
    }

    public function test_oauth_authorization_requires_an_exact_registered_redirect_uri(): void
    {
        $operator = User::factory()->create();
        $client = $this->createClient();

        $this->actingAs($operator)
            ->get($this->authorizationUrl($client, 'https://tasks.hive.test/auth/callback.attacker'))
            ->assertBadRequest();

        $loopbackClient = $this->createClient(redirectUris: ['http://127.0.0.1:8080/callback']);

        $this->get($this->authorizationUrl($loopbackClient, 'http://127.0.0.1:8081/callback'))
            ->assertBadRequest();
    }

    public function test_passport_token_lifetimes_are_short_and_refresh_tokens_are_bounded(): void
    {
        $start = new \DateTimeImmutable('@0');

        $this->assertSame(900, $start->add(Passport::tokensExpireIn())->getTimestamp());
        $this->assertSame(2_592_000, $start->add(Passport::refreshTokensExpireIn())->getTimestamp());
        $this->assertSame(900, $start->add(Passport::personalAccessTokensExpireIn())->getTimestamp());
        $this->assertSame(900, $start->add(Passport::clientCredentialsTokensExpireIn())->getTimestamp());
    }

    /**
     * @param  array<int, string>  $redirectUris
     */
    private function createClient(
        bool $revoked = false,
        ?string $secret = 'client-secret',
        array $redirectUris = ['https://tasks.hive.test/auth/callback'],
    ): Client {
        return Client::query()->forceCreate([
            'name' => 'HiveTasks',
            'secret' => $secret,
            'provider' => null,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => $revoked,
        ]);
    }

    private function authorizationUrl(Client $client, string $redirectUri = 'https://tasks.hive.test/auth/callback'): string
    {
        return '/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'state' => 'security-test-state',
        ]);
    }
}
