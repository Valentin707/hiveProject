<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ResetAdminPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_password_can_be_reset_from_the_cli_and_two_factor_can_be_cleared(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'password' => 'old-password',
            'two_factor_method' => 'totp',
            'two_factor_secret' => 'existing-secret',
            'two_factor_recovery_codes' => ['hashed-code'],
            'two_factor_confirmed_at' => now(),
        ]);

        $this->artisan('hive:reset-admin --reset-2fa')
            ->expectsQuestion('Admin email address', $admin->email)
            ->expectsQuestion('New admin password', 'new-secure-password')
            ->expectsQuestion('Confirm new admin password', 'new-secure-password')
            ->expectsOutputToContain('Administrator password reset successfully.')
            ->assertSuccessful();

        $updatedAdmin = $admin->fresh();
        $this->assertTrue(Hash::check('new-secure-password', $updatedAdmin->password));
        $this->assertNull($updatedAdmin->two_factor_secret);
        $this->assertNull($updatedAdmin->two_factor_confirmed_at);
        $this->assertNull($updatedAdmin->two_factor_recovery_codes);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $admin->id,
            'event_type' => 'cli_admin_reset',
            'severity' => 'critical',
        ]);
    }
}
