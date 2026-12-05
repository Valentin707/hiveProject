<?php

namespace Tests\Feature\Services;

use App\Models\User;
use App\Services\TwoFactorTotpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTotpCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_verification_locks_and_updates_the_replay_counter_inside_a_transaction(): void
    {
        $user = User::factory()->create([
            'two_factor_method' => 'totp',
            'two_factor_secret' => 'test-secret',
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => null,
        ]);
        $baselineTransactionLevel = DB::transactionLevel();
        $google2fa = Mockery::mock(Google2FA::class);
        $google2fa->shouldReceive('verifyKeyNewer')
            ->once()
            ->andReturnUsing(function (string $secret, string $code, int $lastUsedStep, int $window) use ($baselineTransactionLevel): int {
                $this->assertSame('test-secret', $secret);
                $this->assertSame('123456', $code);
                $this->assertSame(0, $lastUsedStep);
                $this->assertSame(1, $window);
                $this->assertGreaterThan($baselineTransactionLevel, DB::transactionLevel());

                return $lastUsedStep + 1;
            });
        $this->app->instance(Google2FA::class, $google2fa);

        $this->assertTrue(app(TwoFactorTotpCode::class)->verifyAndConsume($user, '123456'));
        $this->assertSame($baselineTransactionLevel, DB::transactionLevel());
        $this->assertSame(1, $user->fresh()->two_factor_last_used_step);
    }
}
