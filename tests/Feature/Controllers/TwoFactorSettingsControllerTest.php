<?php

namespace Tests\Feature\Controllers;

use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use App\Services\TwoFactorEmailCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

class TwoFactorSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_setup_confirms_encrypted_secret_and_creates_recovery_codes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)
            ->post(route('settings.2fa.enable'), ['method' => 'totp'])
            ->assertRedirect();

        $encryptedSecret = session('two_factor.setup.secret');
        $secret = Crypt::decryptString($encryptedSecret);
        $this->assertNotSame($secret, $encryptedSecret);

        $response = $this->post(route('settings.2fa.confirm'), [
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ]);

        $response->assertRedirect()
            ->assertSessionHas('two_factor_new_recovery_codes');

        $confirmedUser = $user->fresh();
        $this->assertTrue($confirmedUser->hasEnabledTwoFactor());
        $this->assertSame('totp', $confirmedUser->two_factor_method);
        $this->assertSame($secret, $confirmedUser->two_factor_secret);
        $this->assertCount(8, $confirmedUser->two_factor_recovery_codes);
        $this->assertNotSame($secret, $confirmedUser->getRawOriginal('two_factor_secret'));
    }

    public function test_totp_enrollment_code_cannot_be_replayed_for_login(): void
    {
        $user = User::factory()->create(['password' => 'valid-password']);
        $this->actingAs($user)->post(route('settings.2fa.enable'), ['method' => 'totp']);

        $secret = Crypt::decryptString((string) session('two_factor.setup.secret'));
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->post(route('settings.2fa.confirm'), ['code' => $code])
            ->assertRedirect();

        $this->assertNotNull($user->fresh()->two_factor_last_used_step);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'valid-password',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertSessionHasErrors('two_factor');

        $this->assertGuest();
    }

    public function test_email_two_factor_setup_sends_and_confirms_code(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->actingAs($user)
            ->post(route('settings.2fa.enable'), ['method' => 'email'])
            ->assertRedirect();

        $code = null;
        Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$code, $user): bool {
            $code = $mail->code;

            return $mail->hasTo($user->email);
        });

        $this->post(route('settings.2fa.confirm'), ['code' => $code])
            ->assertRedirect();

        $this->assertSame('email', $user->fresh()->two_factor_method);
        $this->assertTrue($user->fresh()->hasEnabledTwoFactor());
        $this->assertNull($user->fresh()->two_factor_secret);
        $this->assertCount(8, $user->fresh()->two_factor_recovery_codes);
    }

    public function test_email_setup_failure_clears_pending_setup_state(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $emailCodes = $this->mock(TwoFactorEmailCode::class);
        $emailCodes->shouldReceive('forget')
            ->twice()
            ->withArgs(fn (User $candidate, string $purpose): bool => $candidate->is($user) && $purpose === 'setup');
        $emailCodes->shouldReceive('send')
            ->once()
            ->withArgs(fn (User $candidate, string $purpose): bool => $candidate->is($user) && $purpose === 'setup')
            ->andThrow(new RuntimeException('Mail transport unavailable.'));

        $this->post(route('settings.2fa.enable'), ['method' => 'email'])
            ->assertRedirect()
            ->assertSessionHasErrors('two_factor')
            ->assertSessionMissing('two_factor.setup.method');
    }

    public function test_invalid_confirmation_code_does_not_enable_two_factor(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('settings.2fa.enable'), ['method' => 'totp']);

        $this->post(route('settings.2fa.confirm'), ['code' => '000000'])
            ->assertRedirect()
            ->assertSessionHasErrors('two_factor');

        $this->assertFalse($user->fresh()->hasEnabledTwoFactor());
    }

    public function test_expired_setup_is_cleared_and_cannot_be_confirmed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession([
            'two_factor.setup.method' => 'totp',
            'two_factor.setup.secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
            'two_factor.setup.started_at' => now()->subSeconds(601)->timestamp,
        ]);

        $this->post(route('settings.2fa.confirm'), ['code' => '123456'])
            ->assertRedirect()
            ->assertSessionHasErrors('two_factor')
            ->assertSessionMissing('two_factor.setup.secret');
    }

    public function test_recovery_code_rotation_requires_password_and_replaces_codes(): void
    {
        $oldCodes = ['OLD-CODE-0001'];
        $user = User::factory()->create([
            'password' => 'current-password',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $oldCodes,
        ]);

        $this->actingAs($user)
            ->post(route('settings.2fa.recovery-codes'), ['current_password' => 'wrong-password'])
            ->assertSessionHasErrors('current_password');

        $response = $this->post(route('settings.2fa.recovery-codes'), ['current_password' => 'current-password']);
        $response->assertRedirect();

        $newCodes = $user->fresh()->two_factor_recovery_codes;
        $this->assertCount(8, $newCodes);
        $this->assertNotSame($oldCodes, $newCodes);
        $response->assertSessionHas('two_factor_new_recovery_codes', $newCodes);
    }

    public function test_disabling_two_factor_clears_factor_and_login_email_code(): void
    {
        $user = User::factory()->create([
            'password' => 'current-password',
            'two_factor_method' => 'email',
            'two_factor_secret' => 'secret-value',
            'two_factor_recovery_codes' => ['RECOVERY-CODE'],
            'two_factor_confirmed_at' => now(),
        ]);
        Cache::put('2fa_email_otp:'.$user->id, '123456', now()->addMinutes(10));

        $this->actingAs($user)
            ->post(route('settings.2fa.disable'), ['current_password' => 'current-password'])
            ->assertRedirect();

        $disabledUser = $user->fresh();
        $this->assertFalse($disabledUser->hasEnabledTwoFactor());
        $this->assertSame('totp', $disabledUser->two_factor_method);
        $this->assertNull($disabledUser->two_factor_secret);
        $this->assertNull($disabledUser->two_factor_recovery_codes);
        $this->assertFalse(Cache::has('2fa_email_otp:'.$user->id));
    }
}
