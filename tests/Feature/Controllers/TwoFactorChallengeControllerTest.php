<?php

namespace Tests\Feature\Controllers;

use App\Mail\TwoFactorCodeMail;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\TwoFactorEmailCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

class TwoFactorChallengeControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_challenge_page_requires_a_valid_pending_user(): void
    {
        $this->get(route('two-factor.challenge'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('two_factor');
    }

    public function test_valid_totp_code_authenticates_the_pending_user(): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = $this->enabledUser(['two_factor_secret' => $secret]);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), [
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => '2fa.verified',
            'severity' => 'info',
        ]);
    }

    public function test_totp_code_cannot_be_reused_for_a_second_pending_challenge(): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $user = $this->enabledUser([
            'two_factor_secret' => $secret,
            'two_factor_last_used_step' => null,
        ]);
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['code' => $code])->assertRedirect('/');
        $this->assertNotNull($user->fresh()->two_factor_last_used_step);
        auth()->logout();
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertSessionHasErrors('two_factor');

        $this->assertGuest();
    }

    public function test_totp_code_outside_the_accepted_time_window_is_rejected(): void
    {
        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $expiredCode = $google2fa->oathTotp($secret, $google2fa->getTimestamp() - 2);
        $user = $this->enabledUser(['two_factor_secret' => $secret]);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['code' => $expiredCode])
            ->assertSessionHasErrors('two_factor');

        $this->assertGuest();
    }

    public function test_valid_email_code_authenticates_and_consumes_the_code(): void
    {
        $user = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($user));
        Cache::put('2fa_email_otp:'.$user->id, '004219', now()->addMinutes(10));

        $this->post(route('two-factor.verify'), ['code' => '004219'])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertFalse(Cache::has('2fa_email_otp:'.$user->id));
    }

    public function test_recovery_code_authenticates_once_and_is_removed_from_storage(): void
    {
        $recoveryCode = 'ABCD123456';
        $user = $this->enabledUser(['two_factor_recovery_codes' => [Hash::make($recoveryCode)]]);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['recovery_code' => strtolower($recoveryCode)])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame([], $user->fresh()->two_factor_recovery_codes);

        auth()->logout();
        $this->withSession($this->pendingChallenge($user));
        $this->post(route('two-factor.verify'), ['recovery_code' => 'ABCD123456'])
            ->assertSessionHasErrors('two_factor');

        $securityLogs = SecurityLog::query()->where('user_id', $user->getKey())->get()->toJson();
        $this->assertStringNotContainsString($recoveryCode, $securityLogs);
    }

    public function test_legacy_plaintext_recovery_code_is_accepted_and_remaining_codes_are_rehashed(): void
    {
        $remainingCode = 'EFGH123456';
        $user = $this->enabledUser([
            'two_factor_recovery_codes' => ['ABCD123456', $remainingCode],
        ]);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['recovery_code' => 'ABCD123456'])
            ->assertRedirect('/');

        $remainingHashes = $user->fresh()->two_factor_recovery_codes;
        $this->assertCount(1, $remainingHashes);
        $this->assertTrue(Hash::check($remainingCode, $remainingHashes[0]));
    }

    public function test_email_code_request_without_valid_pending_user_returns_generic_error(): void
    {
        Mail::fake();
        $this->withSession([
            'two_factor.user_id' => (string) Str::uuid(),
            'two_factor.started_at' => now()->timestamp,
        ])->post(route('two-factor.challenge.email'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'two_factor' => 'The verification session has expired. Sign in again to continue.',
            ]);

        Mail::assertNothingSent();
    }

    public function test_invalid_code_returns_error_and_logs_failed_challenge(): void
    {
        $user = $this->enabledUser();
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('two_factor');

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => '2fa.failed',
            'severity' => 'warning',
        ]);
    }

    public function test_expired_challenge_clears_pending_session_and_returns_to_login(): void
    {
        $user = $this->enabledUser();
        $session = $this->pendingChallenge($user);
        $session['two_factor.started_at'] = now()->subSeconds(601)->timestamp;
        $this->withSession($session);

        $this->get(route('two-factor.challenge'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('two_factor.user_id');
    }

    public function test_email_code_can_be_resent_and_is_sent_to_the_pending_user(): void
    {
        Mail::fake();
        $user = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($user));

        $this->post(route('two-factor.challenge.email'))
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertSent(TwoFactorCodeMail::class, fn (TwoFactorCodeMail $mail): bool => $mail->hasTo($user->email));
        $this->assertTrue(Cache::has('2fa_email_otp:'.$user->id));
    }

    public function test_sixth_two_factor_request_returns_rate_limit_response_and_logs_warning(): void
    {
        Mail::fake();
        $user = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($user));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('two-factor.challenge.email'))->assertRedirect();
        }

        $this->post(route('two-factor.challenge.email'))
            ->assertTooManyRequests()
            ->assertViewIs('errors.429')
            ->assertSee('Retry in');

        $this->assertDatabaseHas('security_logs', [
            'user_id' => $user->id,
            'event_type' => '2fa.rate_limited',
            'severity' => 'warning',
        ]);
    }

    public function test_two_factor_rate_limit_is_scoped_to_pending_user(): void
    {
        Mail::fake();
        $firstUser = $this->enabledUser(['two_factor_method' => 'email']);
        $secondUser = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($firstUser));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('two-factor.challenge.email'))->assertRedirect();
        }

        $this->withSession($this->pendingChallenge($secondUser));

        $this->post(route('two-factor.challenge.email'))
            ->assertRedirect()
            ->assertSessionHas('status');
    }

    public function test_email_rate_limit_is_shared_with_code_verification_endpoint(): void
    {
        Mail::fake();
        $user = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($user));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('two-factor.challenge.email'))->assertRedirect();
        }

        $this->post(route('two-factor.verify'), ['code' => '123456'])
            ->assertTooManyRequests()
            ->assertViewIs('errors.429');
    }

    public function test_email_delivery_failure_returns_a_clean_challenge_error(): void
    {
        $user = $this->enabledUser(['two_factor_method' => 'email']);
        $this->withSession($this->pendingChallenge($user));
        $this->mock(TwoFactorEmailCode::class)
            ->shouldReceive('send')
            ->once()
            ->withArgs(fn (User $candidate, string $purpose): bool => $candidate->is($user) && $purpose === 'login')
            ->andThrow(new RuntimeException('Mail transport unavailable.'));

        $this->post(route('two-factor.challenge.email'))
            ->assertRedirect()
            ->assertSessionHasErrors('two_factor');
    }

    /** @param array<string, mixed> $attributes */
    private function enabledUser(array $attributes = []): User
    {
        return User::factory()->create([
            'two_factor_method' => 'totp',
            'two_factor_confirmed_at' => now(),
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    private function pendingChallenge(User $user): array
    {
        return [
            'two_factor.user_id' => $user->id,
            'two_factor.started_at' => now()->timestamp,
        ];
    }
}
