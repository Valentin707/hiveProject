<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactorEmailCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly TwoFactorEmailCode $emailCodes,
        private readonly Google2FA $google2fa,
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

        $validated = $request->validate([
            'code' => ['nullable', 'required_without:recovery_code', 'digits:6'],
            'recovery_code' => ['nullable', 'required_without:code', 'string', 'max:64'],
        ]);

        $verified = $request->filled('recovery_code')
            ? $this->consumeRecoveryCode($user, $validated['recovery_code'])
            : $this->verifyCode($user, $validated['code']);

        if (! $verified) {
            return back()->withErrors([
                'two_factor' => 'The verification code is invalid or has expired.',
            ]);
        }

        $remember = (bool) $request->session()->get('two_factor.remember', false);
        $intendedUrl = $request->session()->get('url.intended');
        $this->clearPendingChallenge($request, $user);

        Auth::login($user, $remember);
        $request->session()->regenerate();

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

    private function verifyCode(User $user, string $code): bool
    {
        if ($user->two_factor_method === 'email') {
            return $this->emailCodes->consume($user, 'login', $code);
        }

        $secret = $user->two_factor_secret;

        if (is_string($secret) && $secret !== '' && $this->google2fa->verifyKey($secret, $code, 1)) {
            return true;
        }

        return $this->emailCodes->consume($user, 'login', $code);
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
                if (is_string($recoveryCode) && hash_equals($recoveryCode, $normalizedCode)) {
                    $matchedIndex = $index;
                }
            }

            if ($matchedIndex === null) {
                return false;
            }

            unset($recoveryCodes[$matchedIndex]);
            $lockedUser->forceFill(['two_factor_recovery_codes' => array_values($recoveryCodes)])->save();

            return true;
        });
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
