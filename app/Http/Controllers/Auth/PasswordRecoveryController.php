<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordRecoveryCodes;
use App\Services\RevokeUserSessionsAndTokens;
use App\Services\SecurityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class PasswordRecoveryController extends Controller
{
    public function show(): View
    {
        return view('auth.password-recovery');
    }

    public function store(
        Request $request,
        PasswordRecoveryCodes $recoveryCodes,
        RevokeUserSessionsAndTokens $credentialRevoker,
    ): RedirectResponse {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'recovery_code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{4}(?:-[A-Za-z0-9]{4}){2}\z/'],
            'new_password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);

        $user = $recoveryCodes->resetPassword(
            $validated['email'],
            $validated['recovery_code'],
            $validated['new_password'],
        );

        if (! $user instanceof User) {
            $attemptedUser = User::query()->where('email', $validated['email'])->first();

            SecurityLogger::log(
                'password.recovery_failed',
                'A password recovery code could not be verified.',
                'warning',
                $attemptedUser,
                ['attempted_email' => $validated['email']],
            );

            return back()
                ->withErrors(['recovery_code' => 'The supplied recovery details could not be verified.'])
                ->onlyInput('email');
        }

        $credentialRevoker->revoke($user);

        SecurityLogger::log(
            'password.recovery_succeeded',
            'An account password was reset using a one-time recovery code.',
            'warning',
            $user,
        );

        return to_route('login')->with('status', 'Password reset. Sign in with your new password.');
    }
}
