<?php

namespace Tests\Feature\Listeners;

use App\Listeners\LogOAuthAccessToken;
use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Events\AccessTokenCreated;
use Tests\TestCase;

class LogOAuthAccessTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_event_logs_linked_application_and_user(): void
    {
        $user = User::factory()->create();
        $client = $this->createClient();
        $application = Application::factory()->create([
            'name' => 'HiveTasks',
            'oauth_client_id' => $client->id,
        ]);

        app(LogOAuthAccessToken::class)->handle(new AccessTokenCreated(
            'test-token-id',
            $user->id,
            $client->id,
        ));

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'oauth.granted',
            'severity' => 'info',
        ]);
        $log = $user->securityLogs()->where('event_type', 'oauth.granted')->firstOrFail();
        $this->assertSame($application->id, $log->metadata['application_id']);
        $this->assertSame('HiveTasks', $log->metadata['application_name']);
        $this->assertSame($client->id, $log->metadata['client_id']);
    }

    public function test_unknown_client_is_logged_without_associating_a_user(): void
    {
        app(LogOAuthAccessToken::class)->handle(new AccessTokenCreated(
            'test-token-id',
            null,
            'missing-client-id',
        ));

        $this->assertDatabaseHas('security_logs', [
            'user_id' => null,
            'event_type' => 'oauth.granted',
            'description' => 'OAuth access granted to Unknown OAuth client.',
        ]);
    }

    private function createClient(): Client
    {
        return Client::query()->forceCreate([
            'name' => 'HiveTasks OAuth',
            'secret' => 'client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
    }
}
