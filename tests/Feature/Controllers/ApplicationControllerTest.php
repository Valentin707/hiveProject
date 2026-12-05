<?php

namespace Tests\Feature\Controllers;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ApplicationControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_is_forbidden_from_application_registry(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('applications.index'))
            ->assertForbidden();
    }

    public function test_admin_registry_is_ordered_and_not_cached(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        Application::factory()->create(['name' => 'HiveNews', 'sort_order' => 2]);
        Application::factory()->create(['name' => 'HiveTasks', 'sort_order' => 1]);

        $this->actingAs($admin)
            ->get(route('applications.index'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewHas('applications', fn ($applications): bool => $applications->pluck('name')->all() === ['HiveTasks', 'HiveNews']);
    }

    public function test_admin_can_create_application_with_health_check_url(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('applications.store'), $this->applicationInput([
                'health_check_url' => 'https://tasks.hive.test/health',
            ]))
            ->assertRedirect(route('applications.index'));

        $this->assertDatabaseHas('applications', [
            'name' => 'HiveTasks',
            'url' => 'https://tasks.hive.test',
            'health_check_url' => 'https://tasks.hive.test/health',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_create_application_with_generated_oauth_client(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('applications.store'), $this->applicationInput([
                'auto_generate_client' => true,
            ]))
            ->assertRedirect(route('applications.index'))
            ->assertSessionHas('generated_oauth_credentials');

        $application = Application::query()->where('name', 'HiveTasks')->firstOrFail();
        $client = Client::query()->findOrFail($application->oauth_client_id);
        $credentials = session('generated_oauth_credentials');

        $this->assertSame(['https://tasks.hive.test/auth/callback'], $client->redirect_uris);
        $this->assertSame((string) $client->id, $credentials['client_id']);
        $this->assertSame('https://tasks.hive.test/auth/callback', $credentials['redirect_uri']);
        $this->assertTrue(Hash::check($credentials['plain_secret'], $client->secret));
    }

    public function test_application_updates_toggle_and_delete_persist_changes(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create();

        $this->actingAs($admin)
            ->put(route('applications.update', $application), $this->applicationInput([
                'name' => 'HiveCode',
                'url' => 'https://code.hive.test',
            ]))
            ->assertRedirect(route('applications.index'));

        $this->assertDatabaseHas('applications', [
            'id' => $application->id,
            'name' => 'HiveCode',
            'url' => 'https://code.hive.test',
        ]);

        $this->patch(route('applications.toggle', $application))
            ->assertRedirect(route('applications.index'));

        $this->assertDatabaseHas('applications', ['id' => $application->id, 'is_active' => false]);

        $this->delete(route('applications.destroy', $application))
            ->assertRedirect(route('applications.index'));

        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
    }

    public function test_application_creation_rejects_non_http_urls(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->from(route('applications.index'))
            ->post(route('applications.store'), $this->applicationInput([
                'url' => 'javascript:alert(1)',
            ]))
            ->assertRedirect(route('applications.index'))
            ->assertSessionHasErrors('url');

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_secret_rotation_returns_plaintext_once_and_persists_only_a_hash(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $client = Client::query()->forceCreate([
            'name' => 'HiveTasks',
            'secret' => 'old-secret-value',
            'provider' => null,
            'redirect_uris' => ['https://tasks.hive.test/auth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);
        $application = Application::factory()->create(['oauth_client_id' => $client->id]);

        $response = $this->actingAs($admin)
            ->post(route('applications.rotate-secret', $application));

        $response->assertRedirect(route('applications.index'))
            ->assertSessionHas('generated_oauth_credentials');

        $credentials = session('generated_oauth_credentials');
        $this->assertSame((string) $client->id, $credentials['client_id']);
        $this->assertSame('https://tasks.hive.test/auth/callback', $credentials['redirect_uri']);
        $this->assertTrue(Hash::check($credentials['plain_secret'], $client->fresh()->secret));
        $this->assertDatabaseHas('security_logs', [
            'event_type' => 'admin.oauth_secret_rotated',
            'severity' => 'warning',
        ]);

        $log = SecurityLog::query()->where('event_type', 'admin.oauth_secret_rotated')->firstOrFail();
        $this->assertArrayNotHasKey('plain_secret', $log->metadata ?? []);
    }

    public function test_secret_rotation_creates_and_links_a_client_when_missing(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create(['oauth_client_id' => null]);

        $this->actingAs($admin)
            ->post(route('applications.rotate-secret', $application))
            ->assertRedirect(route('applications.index'))
            ->assertSessionHas('generated_oauth_credentials');

        $this->assertNotNull($application->fresh()->oauth_client_id);
        $this->assertDatabaseHas('oauth_clients', ['id' => $application->fresh()->oauth_client_id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function applicationInput(array $overrides = []): array
    {
        return array_replace([
            'name' => 'HiveTasks',
            'url' => 'https://tasks.hive.test',
            'description' => 'Task orchestration',
            'sort_order' => 1,
            'is_active' => true,
            'auto_generate_client' => false,
        ], $overrides);
    }
}
