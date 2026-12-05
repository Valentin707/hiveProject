<?php

namespace Tests\Feature\Models;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_uses_uuid_and_casts_sort_order_and_active_state(): void
    {
        $application = Application::factory()->create([
            'sort_order' => '17',
            'is_active' => 0,
        ]);

        $this->assertIsString($application->getKey());
        $this->assertFalse($application->getIncrementing());
        $this->assertSame(17, $application->sort_order);
        $this->assertFalse($application->is_active);
    }

    public function test_application_users_relationship_uses_clearance_pivot(): void
    {
        $application = Application::factory()->create();
        $user = User::factory()->create();
        $application->users()->attach($user);

        $this->assertTrue($application->users()->whereKey($user->id)->exists());
        $this->assertTrue($user->applications()->whereKey($application->id)->exists());
    }
}
