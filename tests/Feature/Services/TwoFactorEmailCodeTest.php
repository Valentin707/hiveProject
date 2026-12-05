<?php

namespace Tests\Feature\Services;

use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use App\Services\TwoFactorEmailCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

class TwoFactorEmailCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_code_is_cached_and_consumed_only_once(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $codes = app(TwoFactorEmailCode::class);
        $codes->send($user, 'login');

        $mailCode = null;
        Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$mailCode, $user): bool {
            $mailCode = $mail->code;

            return $mail->hasTo($user->email);
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', $mailCode);
        $this->assertSame($mailCode, Cache::get('2fa_email_otp:'.$user->id));
        $this->assertTrue($codes->consume($user, 'login', $mailCode));
        $this->assertFalse($codes->consume($user, 'login', $mailCode));
    }

    public function test_invalid_submission_does_not_consume_valid_cached_code(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        Cache::put('2fa_email_otp:'.$user->id, '123456', now()->addMinutes(10));
        $codes = app(TwoFactorEmailCode::class);

        $this->assertFalse($codes->consume($user, 'login', '654321'));
        $this->assertSame('123456', Cache::get('2fa_email_otp:'.$user->id));
    }

    public function test_email_code_expires_after_ten_minutes(): void
    {
        $user = User::factory()->create();
        Cache::put('2fa_email_otp:'.$user->id, '123456', now()->addMinutes(10));
        $this->travel(11)->minutes();

        $this->assertFalse(app(TwoFactorEmailCode::class)->consume($user, 'login', '123456'));
        $this->assertFalse(Cache::has('2fa_email_otp:'.$user->id));
    }

    public function test_forget_removes_the_code_for_requested_purpose(): void
    {
        $user = User::factory()->create();
        Cache::put('2fa_setup_email_otp:'.$user->id, '123456', now()->addMinutes(10));

        app(TwoFactorEmailCode::class)->forget($user, 'setup');

        $this->assertFalse(Cache::has('2fa_setup_email_otp:'.$user->id));
    }

    public function test_unknown_purpose_throws_without_sending_mail(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->expectException(InvalidArgumentException::class);

        app(TwoFactorEmailCode::class)->send($user, 'unknown');
    }
}
