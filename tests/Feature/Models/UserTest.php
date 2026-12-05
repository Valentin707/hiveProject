<?php

namespace Tests\Feature\Models;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_uses_string_uuid_and_hides_encrypted_secrets(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => 'totp-secret',
            'two_factor_recovery_codes' => [Hash::make('RECOVERY-CODE')],
        ]);

        $this->assertIsString($user->getKey());
        $this->assertFalse($user->getIncrementing());
        $this->assertSame('operator', $user->role);
        $this->assertSame('totp-secret', $user->fresh()->two_factor_secret);
        $this->assertTrue(Hash::check('RECOVERY-CODE', $user->fresh()->two_factor_recovery_codes[0]));

        $serialized = $user->toArray();
        $this->assertArrayNotHasKey('password', $serialized);
        $this->assertArrayNotHasKey('two_factor_secret', $serialized);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $serialized);
        $this->assertNotSame('totp-secret', $user->getRawOriginal('two_factor_secret'));
    }

    public function test_two_factor_is_disabled_without_confirmation_and_enabled_after_confirmation(): void
    {
        $user = User::factory()->create(['two_factor_confirmed_at' => null]);

        $this->assertFalse($user->hasEnabledTwoFactor());

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->assertTrue($user->fresh()->hasEnabledTwoFactor());
    }

    public function test_mass_assignment_cannot_change_role_or_two_factor_secrets(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $user->fill([
            'role' => User::ROLE_ADMIN,
            'two_factor_secret' => 'attacker-controlled-secret',
            'two_factor_recovery_codes' => ['attacker-controlled-code'],
        ])->save();

        $this->assertSame(User::ROLE_OPERATOR, $user->fresh()->role);
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertNull($user->fresh()->two_factor_recovery_codes);
    }

    public function test_operator_can_access_only_assigned_applications_and_admin_can_access_all(): void
    {
        $operator = User::factory()->create();
        $assignedApplication = Application::factory()->create();
        $unassignedApplication = Application::factory()->create();
        $operator->applications()->attach($assignedApplication);

        $this->assertTrue($operator->canAccessApplication($assignedApplication));
        $this->assertFalse($operator->canAccessApplication($unassignedApplication));

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->assertTrue($admin->canAccessApplication($unassignedApplication));
    }
}
