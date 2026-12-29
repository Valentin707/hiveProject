<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PasswordRecoveryCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_generate_eight_hashed_recovery_codes_for_one_time_display(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.password-recovery-codes'), [
                'current_password' => 'password',
            ])
            ->assertRedirect()
            ->assertSessionHas('password_recovery_new_codes');

        $codes = session('password_recovery_new_codes');
        $storedCodes = json_decode(DB::table('users')->where('id', $user->id)->value('password_recovery_codes'), true);

        $this->assertCount(8, $codes);
        $this->assertCount(8, $storedCodes);

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/\A[A-Z2-9]{4}(?:-[A-Z2-9]{4}){2}\z/', $code);
            $this->assertTrue(collect($storedCodes)->contains(
                fn (string $hash): bool => Hash::check(str_replace('-', '', $code), $hash),
            ));
        }

        $settingsResponse = $this->get(route('settings.index'))->assertOk();
        $settingsResponse->assertSee($codes[0]);
        $this->get(route('settings.index'))->assertDontSee($codes[0]);
    }

    public function test_valid_recovery_code_resets_password_once_and_preserves_two_factor(): void
    {
        config()->set('session.driver', 'database');
        $recoveryCodes = app(PasswordRecoveryCodes::class);
        $codes = $recoveryCodes->generate();
        $user = User::factory()->create([
            'password' => 'old-password',
            'password_recovery_codes' => $recoveryCodes->hash($codes),
            'two_factor_method' => 'totp',
            'two_factor_secret' => 'existing-secret',
            'two_factor_confirmed_at' => now(),
        ]);
        $sessionId = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.21',
            'user_agent' => 'Other browser session',
            'payload' => '{}',
            'last_activity' => now()->timestamp,
        ]);

        $this->post(route('password.recovery.store'), [
            'email' => $user->email,
            'recovery_code' => $codes[0],
            'new_password' => 'new-secure-password',
            'new_password_confirmation' => 'new-secure-password',
        ])->assertRedirect(route('login'));

        $updatedUser = $user->fresh();
        $this->assertTrue(Hash::check('new-secure-password', $updatedUser->password));
        $this->assertCount(7, $updatedUser->password_recovery_codes);
        $this->assertTrue($updatedUser->hasEnabledTwoFactor());
        $this->assertSame('existing-secret', $updatedUser->two_factor_secret);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'password.recovery_succeeded',
        ]);

        $this->post(route('password.recovery.store'), [
            'email' => $user->email,
            'recovery_code' => $codes[0],
            'new_password' => 'another-secure-password',
            'new_password_confirmation' => 'another-secure-password',
        ])->assertSessionHasErrors('recovery_code');

        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'password.recovery_failed',
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'new-secure-password',
        ])->assertRedirect(route('two-factor.challenge'));
    }

    public function test_invalid_code_is_rejected_without_changing_password(): void
    {
        $recoveryCodes = app(PasswordRecoveryCodes::class);
        $user = User::factory()->create([
            'password' => 'old-password',
            'password_recovery_codes' => $recoveryCodes->hash($recoveryCodes->generate()),
        ]);

        $this->post(route('password.recovery.store'), [
            'email' => $user->email,
            'recovery_code' => 'AAAA-BBBB-CCCC',
            'new_password' => 'new-secure-password',
            'new_password_confirmation' => 'new-secure-password',
        ])->assertSessionHasErrors('recovery_code');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_password_recovery_endpoint_is_limited_to_five_attempts_per_minute_and_logs_lockout(): void
    {
        $user = User::factory()->create();
        $payload = [
            'email' => $user->email,
            'recovery_code' => 'AAAA-BBBB-CCCC',
            'new_password' => 'new-secure-password',
            'new_password_confirmation' => 'new-secure-password',
        ];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('password.recovery.store'), $payload)->assertSessionHasErrors('recovery_code');
        }

        $this->post(route('password.recovery.store'), $payload)->assertTooManyRequests();

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => 'password.recovery_rate_limited',
        ]);
    }
}
