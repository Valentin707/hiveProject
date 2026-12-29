<?php

namespace App\Http\Controllers;

use App\Services\PasswordRecoveryCodes;
use App\Services\RevokeUserSessionsAndTokens;
use App\Services\SecurityLogger;
use App\Services\TwoFactorEmailCode;
use App\Services\TwoFactorQrCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function __construct(private readonly RevokeUserSessionsAndTokens $credentialRevoker) {}

    public function index(Request $request, TwoFactorEmailCode $emailCodes, TwoFactorQrCode $qrCode): View
    {
        $user = $request->user();
        $tokens = $user->tokens()
            ->with('client')
            ->where('revoked', false)
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->latest('created_at')
            ->get();
        $securityLogs = $user->securityLogs()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $setupMethod = $request->session()->get('two_factor.setup.method');
        $setupStartedAt = (int) $request->session()->get('two_factor.setup.started_at', 0);
        $setupSecret = null;
        $setupQrSvg = null;

        if ($user->hasEnabledTwoFactor()) {
            $emailCodes->forget($user, 'setup');
            $request->session()->forget([
                'two_factor.setup.method',
                'two_factor.setup.secret',
                'two_factor.setup.started_at',
            ]);
            $setupMethod = null;
        } elseif (
            ! in_array($setupMethod, ['totp', 'email'], true)
            || $setupStartedAt === 0
            || now()->timestamp - $setupStartedAt > 600
        ) {
            $emailCodes->forget($user, 'setup');
            $request->session()->forget([
                'two_factor.setup.method',
                'two_factor.setup.secret',
                'two_factor.setup.started_at',
            ]);
            $setupMethod = null;
        } elseif ($setupMethod === 'totp') {
            $encryptedSecret = $request->session()->get('two_factor.setup.secret');

            if (is_string($encryptedSecret) && $encryptedSecret !== '') {
                $setupSecret = Crypt::decryptString($encryptedSecret);
                $setupQrSvg = $qrCode->svg($user->email, $setupSecret);
            }
        }

        return view('settings', [
            'user' => $user,
            'tokens' => $tokens,
            'securityLogs' => $securityLogs,
            'twoFactorEnabled' => $user->hasEnabledTwoFactor(),
            'twoFactorMethod' => $user->two_factor_method,
            'twoFactorSetupMethod' => $setupMethod,
            'twoFactorSetupSecret' => $setupSecret,
            'twoFactorSetupQrSvg' => $setupQrSvg,
            'newRecoveryCodes' => $request->session()->get('two_factor_new_recovery_codes'),
            'newPasswordRecoveryCodes' => $request->session()->get('password_recovery_new_codes'),
        ]);
    }

    public function generatePasswordRecoveryCodes(Request $request, PasswordRecoveryCodes $recoveryCodes): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
        ]);

        $codes = $recoveryCodes->generate();
        $request->user()->forceFill([
            'password_recovery_codes' => $recoveryCodes->hash($codes),
        ])->save();

        $request->session()->flash('password_recovery_new_codes', $codes);
        SecurityLogger::log(
            'password.recovery_codes_regenerated',
            'One-time password recovery codes were generated or regenerated.',
            'warning',
            $request->user(),
        );

        return back()->with('status', 'Password recovery codes generated. Save them now; they will not be shown again.');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user),
            ],
        ];

        $email = $request->input('email');

        if (is_string($email) && trim($email) !== $user->email) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $validated = $request->validate($rules);

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ])->save();

        return back()->with('status', 'Operator identity updated.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => [
                'required',
                'string',
                'confirmed',
                'different:current_password',
                Password::min(12),
            ],
        ]);

        $user = $request->user();
        $user->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();

        Auth::logoutOtherDevices($validated['password']);
        $this->credentialRevoker->revoke($user);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login')->with('status', 'Password updated. Sign in again to continue.');
    }

    public function revokeToken(Request $request, string $tokenId): RedirectResponse
    {
        $token = $request->user()->tokens()
            ->with('refreshToken')
            ->whereKey($tokenId)
            ->firstOrFail();

        $token->refreshToken?->revoke();
        $token->revoke();

        return back()->with('status', 'OAuth session disconnected.');
    }
}
