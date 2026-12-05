<?php

namespace Tests\Feature;

use App\Models\Passport\Client;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PassportClientMassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_mass_assignment_cannot_change_client_secret_or_authorization_settings(): void
    {
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks OAuth',
            'secret' => 'original-client-secret',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);

        $assignmentRejected = false;

        try {
            $client->fill([
                'secret' => 'attacker-controlled-secret',
                'redirect_uris' => ['https://attacker.test/callback'],
                'grant_types' => ['client_credentials'],
                'revoked' => true,
            ])->save();

            $this->fail('Guarded client attributes should not be mass assignable.');
        } catch (MassAssignmentException) {
            $assignmentRejected = true;
        }

        $persistedClient = $client->fresh();

        $this->assertFalse($persistedClient->revoked);
        $this->assertSame(['https://tasks.hive.test/auth/callback'], $persistedClient->redirect_uris);
        $this->assertSame(['authorization_code', 'refresh_token'], $persistedClient->grant_types);
        $this->assertTrue(Hash::check('original-client-secret', $persistedClient->secret));
        $this->assertTrue($assignmentRejected);
        $this->assertFalse($persistedClient->isFillable('secret'));
    }
}
