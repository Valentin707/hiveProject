<?php

namespace Tests\Feature\Services;

use App\Models\SecurityLog;
use App\Models\User;
use App\Services\SecurityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SecurityLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_persists_event_user_severity_and_metadata(): void
    {
        $user = User::factory()->create();
        SecurityLogger::log('auth.failed', 'Credential verification failed.', 'warning', $user, ['method' => 'password']);

        $log = SecurityLog::query()->where('event_type', 'auth.failed')->firstOrFail();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('warning', $log->severity);
        $this->assertSame(['method' => 'password'], $log->metadata);
        $this->assertNotNull($log->created_at);
    }

    public function test_log_rejects_unsupported_severity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SecurityLogger::log('security.event', 'Description', 'debug');
    }
}
