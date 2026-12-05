<?php

namespace Tests\Feature\Seeders;

use App\Models\Application;
use Database\Seeders\ApplicationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_default_nodes_and_is_idempotent(): void
    {
        $seeder = app(ApplicationSeeder::class);
        $seeder->run();
        $seeder->run();

        $this->assertDatabaseCount('applications', 5);
        $this->assertDatabaseHas('applications', [
            'name' => 'HiveTasks',
            'url' => 'https://hive.test',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $this->assertSame(['HiveTasks', 'HiveCode', 'HiveNews', 'HiveLinks', 'HiveVault'], Application::query()->orderBy('sort_order')->pluck('name')->all());
    }

    public function test_seeder_does_not_overwrite_existing_registry_data(): void
    {
        $existingApplication = Application::factory()->create(['name' => 'Custom Node']);

        app(ApplicationSeeder::class)->run();

        $this->assertDatabaseCount('applications', 1);
        $this->assertSame('Custom Node', $existingApplication->fresh()->name);
    }
}
