<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SecurityLogger;
use App\Services\TwoFactorEmailCode;
use App\Services\TwoFactorTotpCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly TwoFactorEmailCode $emailCodes,
        private readonly TwoFactorTotpCode $totpCodes,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        if (Auth::check()) {
            return to_route('dashboard');
        }

        $user = $this->pendingUser($request);

        if ($user === null) {
            return to_route('login')->withErrors([
                'two_factor' => 'The verification session has expired. Sign in again to continue.',
            ]);
        }

        return view('auth.two-factor-challenge', [
            'method' => $user->two_factor_method,
            'email' => $user->email,
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return to_route('dashboard');
        }

        $user = $this->pendingUser($request);

        if ($user === null) {
            return to_route('login')->withErrors([
                'two_factor' => 'The verification session has expired. Sign in again to continue.',
            ]);
        }

        try {
            $validated = $request->validate([
                'code' => ['nullable', 'required_without:recovery_code', 'digits:6'],
                'recovery_code' => ['nullable', 'required_without:code', 'string', 'max:64'],
            ]);
        } catch (ValidationException $exception) {
            SecurityLogger::log(
                '2fa.failed',
                'A second-factor verification submission was invalid.',
                'warning',
                $user,
                ['method' => $this->challengeMethodLabel($user, $request->filled('recovery_code'))],
            );

            throw $exception;
        }

        $isRecoveryCode = $request->filled('recovery_code');
        $method = $isRecoveryCode
            ? 'Recovery Code'
            : $this->verifyCode($user, $validated['code']);
        $verified = $isRecoveryCode
            ? $this->consumeRecoveryCode($user, $validated['recovery_code'])
            : $method !== null;

        if (! $verified) {
            SecurityLogger::log(
                '2fa.failed',
                'A second-factor verification attempt failed.',
                'warning',
                $user,
                ['method' => $method ?? $this->challengeMethodLabel($user, false)],
            );

            return back()->withErrors([
                'two_factor' => 'The verification code is invalid or has expired.',
            ]);
        }

        SecurityLogger::log('2fa.verified', 'The second-factor challenge was verified.', 'info', $user, [
            'method' => $method,
        ]);

        $remember = (bool) $request->session()->get('two_factor.remember', false);
        $intendedUrl = $request->session()->get('url.intended');
        $this->clearPendingChallenge($request, $user);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        SecurityLogger::log('auth.login', 'Operator authenticated after second-factor verification.', 'info', $user, [
            'method' => $method,
        ]);

        if (is_string($intendedUrl)) {
            $request->session()->put('url.intended', $intendedUrl);
        }

        return redirect()->intended('/');
    }

    public function sendEmailCode(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            return to_route('dashboard');
        }

        $user = $this->pendingUser($request);

        if ($user === null) {
            return to_route('login')->withErrors([
                'two_factor' => 'The verification session has expired. Sign in again to continue.',
            ]);
        }

        try {
            $this->emailCodes->send($user, 'login');
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'two_factor' => 'The verification email could not be sent. Please try again.',
            ]);
        }

        $request->session()->put('two_factor.started_at', now()->timestamp);

        return back()->with('status', 'A new verification code has been sent to your email.');
    }

    private function pendingUser(Request $request): ?User
    {
        $userId = $request->session()->get('two_factor.user_id');
        $startedAt = (int) $request->session()->get('two_factor.started_at', 0);

        if (! is_string($userId) || $startedAt === 0) {
            return null;
        }

        $user = User::query()->find($userId);

        if ($user === null || ! $user->hasEnabledTwoFactor() || now()->timestamp - $startedAt > 600) {
            if ($user instanceof User) {
                $this->emailCodes->forget($user, 'login');
            } else {
                Cache::forget('2fa_email_otp:'.$userId);
            }

            $request->session()->forget([
                'two_factor.user_id',
                'two_factor.remember',
                'two_factor.started_at',
            ]);

            return null;
        }

        return $user;
    }

    private function verifyCode(User $user, string $code): ?string
    {
        if ($user->two_factor_method === 'email') {
            return $this->emailCodes->consume($user, 'login', $code) ? 'Email OTP' : null;
        }

        if ($this->totpCodes->verifyAndConsume($user, $code)) {
            return 'TOTP';
        }

        return $this->emailCodes->consume($user, 'login', $code) ? 'Email OTP' : null;
    }

    private function challengeMethodLabel(User $user, bool $isRecoveryCode): string
    {
        if ($isRecoveryCode) {
            return 'Recovery Code';
        }

        return $user->two_factor_method === 'email' ? 'Email OTP' : 'TOTP or Email OTP';
    }

    private function consumeRecoveryCode(User $user, string $submittedCode): bool
    {
        return DB::transaction(function () use ($user, $submittedCode): bool {
            $lockedUser = User::query()->lockForUpdate()->find($user->getKey());

            if (! $lockedUser instanceof User || ! $lockedUser->hasEnabledTwoFactor()) {
                return false;
            }

            $recoveryCodes = $lockedUser->two_factor_recovery_codes;

            if (! is_array($recoveryCodes)) {
                return false;
            }

            $normalizedCode = strtoupper(trim($submittedCode));
            $matchedIndex = null;

            foreach ($recoveryCodes as $index => $recoveryCode) {
                if (is_string($recoveryCode) && $this->recoveryCodeMatches($recoveryCode, $normalizedCode)) {
                    $matchedIndex = $index;
                }
            }

            if ($matchedIndex === null) {
                return false;
            }

            unset($recoveryCodes[$matchedIndex]);
            $remainingCodes = array_values($recoveryCodes);

            foreach ($remainingCodes as $index => $recoveryCode) {
                if (is_string($recoveryCode) && ! $this->isHashedRecoveryCode($recoveryCode)) {
                    $remainingCodes[$index] = Hash::make(strtoupper(trim($recoveryCode)));
                }
            }

            $lockedUser->forceFill(['two_factor_recovery_codes' => $remainingCodes])->save();

            return true;
        });
    }

    private function recoveryCodeMatches(string $storedCode, string $submittedCode): bool
    {
        if (! $this->isHashedRecoveryCode($storedCode)) {
            return hash_equals($storedCode, $submittedCode);
        }

        return Hash::check($submittedCode, $storedCode);
    }

    private function isHashedRecoveryCode(string $recoveryCode): bool
    {
        return (password_get_info($recoveryCode)['algoName'] ?? 'unknown') !== 'unknown';
    }

    private function clearPendingChallenge(Request $request, User $user): void
    {
        $this->emailCodes->forget($user, 'login');
        $request->session()->forget([
            'two_factor.user_id',
            'two_factor.remember',
            'two_factor.started_at',
        ]);
    }
}
