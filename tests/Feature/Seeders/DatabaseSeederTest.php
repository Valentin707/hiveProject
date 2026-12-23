<?php

namespace Tests\Feature\Seeders;

use App\Models\Application;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_seeder_creates_only_the_configured_admin_account(): void
    {
        config()->set('hive.admin.name', 'Hive Admin');
        config()->set('hive.admin.email', 'admin@hive.test');
        config()->set('hive.admin.password', 'admin-test-password');

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseHas('users', [
            'email' => 'admin@hive.test',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    public function test_default_seeder_leaves_existing_applications_unchanged(): void
    {
        config()->set('hive.admin.name', 'Hive Admin');
        config()->set('hive.admin.email', 'admin@hive.test');
        config()->set('hive.admin.password', 'admin-test-password');
        $existingApplication = Application::factory()->create(['name' => 'Custom Node']);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('applications', 1);
        $this->assertSame('Custom Node', $existingApplication->fresh()->name);
    }
}
