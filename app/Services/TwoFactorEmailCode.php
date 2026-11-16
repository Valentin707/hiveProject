<?php

namespace App\Services;

use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

class TwoFactorEmailCode
{
    public function send(User $user, string $purpose): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $cacheKey = $this->cacheKey($user, $purpose);

        Cache::put($cacheKey, $code, now()->addMinutes(10));

        try {
            Mail::to($user->email)->send(new TwoFactorCodeMail($code));
        } catch (Throwable $exception) {
            Cache::forget($cacheKey);

            throw $exception;
        }
    }

    public function consume(User $user, string $purpose, string $submittedCode): bool
    {
        $cacheKey = $this->cacheKey($user, $purpose);

        return (bool) Cache::lock($cacheKey.':consume-lock', 5)->get(function () use ($cacheKey, $submittedCode): bool {
            $cachedCode = Cache::get($cacheKey);

            if (! is_string($cachedCode) || ! hash_equals($cachedCode, $submittedCode)) {
                return false;
            }

            Cache::forget($cacheKey);

            return true;
        });
    }

    public function forget(User $user, string $purpose): void
    {
        Cache::forget($this->cacheKey($user, $purpose));
    }

    private function cacheKey(User $user, string $purpose): string
    {
        return match ($purpose) {
            'login' => '2fa_email_otp:'.$user->getKey(),
            'setup' => '2fa_setup_email_otp:'.$user->getKey(),
            default => throw new InvalidArgumentException('Unsupported email verification purpose.'),
        };
    }
}
