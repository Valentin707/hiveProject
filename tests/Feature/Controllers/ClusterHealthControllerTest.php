<?php

namespace Tests\Feature\Controllers;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClusterHealthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_health_response_only_probes_active_assigned_applications(): void
    {
        $operator = User::factory()->create();
        $assignedApplication = Application::factory()->create([
            'url' => 'https://tasks.hive.test',
            'health_check_url' => 'https://tasks.hive.test/health',
        ]);
        $unassignedApplication = Application::factory()->create(['url' => 'https://news.hive.test']);
        $inactiveApplication = Application::factory()->create([
            'url' => 'https://inactive.hive.test',
            'is_active' => false,
        ]);
        $operator->applications()->attach($assignedApplication);
        Http::fake([
            'https://tasks.hive.test/health' => Http::response('', 200),
            'https://news.hive.test/*' => Http::response('', 200),
            'https://inactive.hive.test/*' => Http::response('', 200),
        ]);

        $response = $this->actingAs($operator)->getJson(route('cluster.health'));

        $response->assertOk()
            ->assertJsonPath($assignedApplication->id.'.status', 'online')
            ->assertJsonMissingPath($unassignedApplication->id)
            ->assertJsonMissingPath($inactiveApplication->id)
            ->assertHeader('Cache-Control', 'no-store, private');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://tasks.hive.test/health');
    }

    public function test_redirect_response_is_reported_as_online_and_cached(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create(['url' => 'https://tasks.hive.test/health']);
        Http::fake(['https://tasks.hive.test/health' => Http::response('', 302)]);

        $this->actingAs($admin)->getJson(route('cluster.health'))
            ->assertOk()
            ->assertJsonPath($application->id.'.status', 'online');
        $this->getJson(route('cluster.health'))
            ->assertJsonPath($application->id.'.status', 'online');

        $this->assertCount(1, Http::recorded());
    }

    public function test_server_errors_and_connection_failures_are_reported_offline(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $application = Application::factory()->create(['url' => 'https://error.hive.test/health']);
        Http::fake(['https://error.hive.test/health' => Http::response('', 503)]);

        $this->actingAs($admin)->getJson(route('cluster.health'))
            ->assertJsonPath($application->id.'.status', 'offline');

        Cache::flush();
        Http::fake(['https://error.hive.test/health' => Http::failedConnection()]);

        $this->getJson(route('cluster.health'))
            ->assertJsonPath($application->id.'.status', 'offline');
    }
}
