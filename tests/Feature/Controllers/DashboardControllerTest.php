<?php

namespace Tests\Feature\Controllers;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_dashboard_request_redirects_to_login(): void
    {
        $this->get('/')
            ->assertRedirect(route('login'));
    }

    public function test_operator_dashboard_only_includes_active_assigned_applications(): void
    {
        $operator = User::factory()->create();
        $assignedApplication = Application::factory()->create(['name' => 'HiveTasks', 'sort_order' => 1]);
        $inactiveApplication = Application::factory()->create(['name' => 'Inactive', 'is_active' => false]);
        $unassignedApplication = Application::factory()->create(['name' => 'Unassigned']);
        $operator->applications()->attach([$assignedApplication->id, $inactiveApplication->id]);

        $this->actingAs($operator)
            ->get('/')
            ->assertOk()
            ->assertDontSee('Nodes // Registry')
            ->assertViewHas('applications', fn ($applications): bool => $applications->pluck('id')->all() === [$assignedApplication->id]);
    }

    public function test_admin_dashboard_includes_all_active_applications(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $firstApplication = Application::factory()->create(['name' => 'HiveTasks', 'sort_order' => 1]);
        $secondApplication = Application::factory()->create(['name' => 'HiveNews', 'sort_order' => 2]);
        Application::factory()->create(['is_active' => false]);

        $this->actingAs($admin)
            ->get('/')
            ->assertOk()
            ->assertSee('Nodes // Registry')
            ->assertViewHas('applications', fn ($applications): bool => $applications->pluck('id')->all() === [
                $firstApplication->id,
                $secondApplication->id,
            ]);
    }
}
