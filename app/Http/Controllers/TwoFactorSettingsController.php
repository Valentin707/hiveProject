<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SecurityLogger;
use App\Services\TwoFactorEmailCode;
use App\Services\TwoFactorTotpCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Throwable;

class TwoFactorSettingsController extends Controller
{
    public function __construct(
        private readonly TwoFactorEmailCode $emailCodes,
        private readonly Google2FA $google2fa,
        private readonly TwoFactorTotpCode $totpCodes,
    ) {}

    public function enable(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->hasEnabledTwoFactor()) {
            return back()->withErrors(['two_factor' => 'Two-factor authentication is already active.']);
        }

        $validated = $request->validate([
            'method' => ['required', 'string', Rule::in(['totp', 'email'])],
            'current_password' => ['required', 'current_password'],
        ]);

        $this->clearSetup($request, $user);
        $request->session()->put([
            'two_factor.setup.method' => $validated['method'],
            'two_factor.setup.started_at' => now()->timestamp,
        ]);

        if ($validated['method'] === 'totp') {
            $secret = $this->google2fa->generateSecretKey();
            $request->session()->put('two_factor.setup.secret', Crypt::encryptString($secret));

            return back()->with('status', 'Scan the authenticator QR code, then confirm with a current code.');
        }

        try {
            $this->emailCodes->send($user, 'setup');
        } catch (Throwable $exception) {
            report($exception);
            $this->clearSetup($request, $user);

            return back()->withErrors(['two_factor' => 'The confirmation email could not be sent. Please try again.']);
        }

        return back()->with('status', 'A confirmation code has been sent to your account email.');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $method = $request->session()->get('two_factor.setup.method');
        $startedAt = (int) $request->session()->get('two_factor.setup.started_at', 0);

        if (
            $user->hasEnabledTwoFactor()
            || ! in_array($method, ['totp', 'email'], true)
            || $startedAt === 0
            || now()->timestamp - $startedAt > 600
        ) {
            $this->clearSetup($request, $user);

            return back()->withErrors(['two_factor' => 'The 2FA setup session expired. Start setup again.']);
        }

        try {
            $validated = $request->validate([
                'code' => ['required', 'digits:6'],
                'current_password' => ['required', 'current_password'],
            ]);
        } catch (ValidationException $exception) {
            SecurityLogger::log(
                '2fa.failed',
                'A two-factor enrollment confirmation submission was invalid.',
                'warning',
                $user,
                ['method' => $method === 'totp' ? 'TOTP' : 'Email OTP', 'stage' => 'setup'],
            );

            throw $exception;
        }

        if (! $this->confirmCode($request, $user, $method, $validated['code'])) {
            SecurityLogger::log(
                '2fa.failed',
                'A two-factor enrollment confirmation failed.',
                'warning',
                $user,
                ['method' => $method === 'totp' ? 'TOTP' : 'Email OTP', 'stage' => 'setup'],
            );

            return back()->withErrors(['two_factor' => 'The confirmation code is invalid or expired.']);
        }

        $recoveryCodes = $this->generateRecoveryCodes();
        $secret = $method === 'totp'
            ? Crypt::decryptString((string) $request->session()->get('two_factor.setup.secret'))
            : null;
        $user->forceFill([
            'two_factor_method' => $method,
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $this->hashRecoveryCodes($recoveryCodes),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->clearSetup($request, $user);
        $request->session()->flash('two_factor_new_recovery_codes', $recoveryCodes);
        SecurityLogger::log('2fa.enabled', 'Two-factor authentication was enabled.', 'warning', $user, [
            'method' => $method === 'totp' ? 'TOTP' : 'Email OTP',
        ]);

        return back()->with('status', 'Two-factor authentication is active. Save your recovery codes now.');
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if (! $user->hasEnabledTwoFactor()) {
            return back()->withErrors(['two_factor' => 'Enable two-factor authentication before generating recovery codes.']);
        }

        $recoveryCodes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->hashRecoveryCodes($recoveryCodes)])->save();
        $request->session()->flash('two_factor_new_recovery_codes', $recoveryCodes);
        SecurityLogger::log('2fa.recovery_codes_regenerated', 'Emergency recovery codes were regenerated.', 'warning', $user);

        return back()->with('status', 'Recovery codes regenerated. The previous codes are no longer valid.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if (! $user->hasEnabledTwoFactor()) {
            return back()->withErrors(['two_factor' => 'Two-factor authentication is already disabled.']);
        }

        $user->forceFill([
            'two_factor_method' => 'totp',
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->emailCodes->forget($user, 'login');
        $this->clearSetup($request, $user);
        SecurityLogger::log('2fa.disabled', 'Two-factor authentication was disabled.', 'warning', $user);

        return back()->with('status', 'Two-factor authentication has been disabled.');
    }

    private function confirmCode(Request $request, User $user, string $method, string $code): bool
    {
        if ($method === 'email') {
            return $this->emailCodes->consume($user, 'setup', $code);
        }

        $encryptedSecret = $request->session()->get('two_factor.setup.secret');

        if (! is_string($encryptedSecret) || $encryptedSecret === '') {
            return false;
        }

        $secret = Crypt::decryptString($encryptedSecret);

        return $this->totpCodes->verifyAndConsumeSetup($user, $secret, $code);
    }

    /**
     * @return array<int, string>
     */
    private function generateRecoveryCodes(): array
    {
        return array_map(
            static fn (): string => Str::upper(Str::random(10)),
            range(1, 8),
        );
    }

    /**
     * @param  array<int, string>  $recoveryCodes
     * @return array<int, string>
     */
    private function hashRecoveryCodes(array $recoveryCodes): array
    {
        return array_map(static fn (string $recoveryCode): string => Hash::make($recoveryCode), $recoveryCodes);
    }

    private function clearSetup(Request $request, User $user): void
    {
        $this->emailCodes->forget($user, 'setup');
        $request->session()->forget([
            'two_factor.setup.method',
            'two_factor.setup.secret',
            'two_factor.setup.started_at',
        ]);
    }
}
