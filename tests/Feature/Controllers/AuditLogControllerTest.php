<?php

namespace Tests\Feature\Controllers;

use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_is_forbidden_from_audit_log_stream(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('audit-logs.index'))
            ->assertForbidden();
    }

    public function test_admin_can_filter_events_by_severity_category_and_user(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $operator = User::factory()->create();
        $matchingLog = $this->createLog($operator, 'oauth.granted', 'critical');
        $this->createLog($operator, 'auth.login', 'critical');
        $this->createLog($admin, 'oauth.denied', 'info');

        $this->actingAs($admin)
            ->get(route('audit-logs.index', [
                'severity' => 'critical',
                'category' => 'oauth',
                'user_id' => $operator->id,
            ]))
            ->assertOk()
            ->assertViewHas('logs', fn ($logs): bool => $logs->count() === 1 && $logs->first()->id === $matchingLog->id)
            ->assertViewHas('filters.severity', 'critical')
            ->assertViewHas('filters.category', 'oauth')
            ->assertViewHas('filters.user_id', $operator->id);
    }

    public function test_prune_removes_events_older_than_thirty_days_only(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->freezeTime();
        $oldLog = $this->createLog($admin, 'auth.failed', 'warning', now()->subDays(31));
        $cutoffLog = $this->createLog($admin, 'auth.failed', 'warning', now()->subDays(30));
        $recentLog = $this->createLog($admin, 'auth.login', 'info', now()->subDays(29));

        $this->actingAs($admin)
            ->delete(route('audit-logs.prune'))
            ->assertRedirect(route('audit-logs.index'))
            ->assertSessionHas('status', 'Pruned 1 security event(s) older than 30 days.');

        $this->assertDatabaseMissing('security_logs', ['id' => $oldLog->id]);
        $this->assertDatabaseHas('security_logs', ['id' => $cutoffLog->id]);
        $this->assertDatabaseHas('security_logs', ['id' => $recentLog->id]);
    }

    private function createLog(User $user, string $event, string $severity, mixed $createdAt = null): SecurityLog
    {
        return SecurityLog::query()->create([
            'user_id' => $user->id,
            'event_type' => $event,
            'severity' => $severity,
            'description' => 'Test security event',
            'metadata' => ['source' => 'test'],
            'created_at' => $createdAt ?? now(),
        ]);
    }
}
