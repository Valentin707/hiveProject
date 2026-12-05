<?php

namespace Tests\Feature\Listeners;

use App\Listeners\PruneDuplicateOAuthTokens;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Token;
use Tests\TestCase;

class PruneDuplicateOAuthTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_token_revokes_other_active_tokens_for_same_user_and_client(): void
    {
        $user = User::factory()->create();
        $client = $this->createClient();
        $otherClient = $this->createClient('HiveNews');
        $oldToken = $this->createToken($user, $client);
        $newToken = $this->createToken($user, $client);
        $otherClientToken = $this->createToken($user, $otherClient);
        $revokedToken = $this->createToken($user, $client, revoked: true);

        app(PruneDuplicateOAuthTokens::class)->handle(new AccessTokenCreated(
            $newToken->id,
            $user->id,
            $client->id,
        ));

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $oldToken->id, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $newToken->id, 'revoked' => false]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $otherClientToken->id, 'revoked' => false]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $revokedToken->id, 'revoked' => true]);
    }

    public function test_client_credentials_event_does_not_prune_user_tokens(): void
    {
        $client = $this->createClient();
        $user = User::factory()->create();
        $token = $this->createToken($user, $client);

        app(PruneDuplicateOAuthTokens::class)->handle(new AccessTokenCreated(
            (string) Str::uuid(),
            null,
            $client->id,
        ));

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $token->id, 'revoked' => false]);
    }

    private function createClient(string $name = 'HiveTasks'): Client
    {
        return Client::query()->forceCreate([
            'name' => $name,
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
    }

    private function createToken(User $user, Client $client, bool $revoked = false): Token
    {
        return Token::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'client_id' => $client->id,
            'name' => 'Test token',
            'scopes' => [],
            'revoked' => $revoked,
        ]);
    }
}
