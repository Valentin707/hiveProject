<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorTotpCode
{
    public function __construct(private readonly Google2FA $google2fa) {}

    public function verifyAndConsume(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if (
                ! $lockedUser instanceof User
                || ! $lockedUser->hasEnabledTwoFactor()
                || $lockedUser->two_factor_method !== 'totp'
                || ! is_string($lockedUser->two_factor_secret)
                || $lockedUser->two_factor_secret === ''
            ) {
                return false;
            }

            return $this->verifyAndRecord($lockedUser, $lockedUser->two_factor_secret, $code);
        });
    }

    public function verifyAndConsumeSetup(User $user, string $secret, string $code): bool
    {
        return DB::transaction(function () use ($user, $secret, $code): bool {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if (! $lockedUser instanceof User || $lockedUser->hasEnabledTwoFactor()) {
                return false;
            }

            return $this->verifyAndRecord($lockedUser, $secret, $code);
        });
    }

    private function verifyAndRecord(User $user, string $secret, string $code): bool
    {
        $lastUsedStep = (int) ($user->two_factor_last_used_step ?? 0);
        $verifiedStep = $this->google2fa->verifyKeyNewer($secret, $code, $lastUsedStep, 1);

        if (! is_int($verifiedStep) || $verifiedStep <= $lastUsedStep) {
            return false;
        }

        $user->forceFill(['two_factor_last_used_step' => $verifiedStep])->save();

        return true;
    }
}
