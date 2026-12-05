<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SecurityLogger;
use App\Services\TwoFactorEmailCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Throwable;

class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request, TwoFactorEmailCode $emailCodes): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);
        $credentials = [
            'email' => $validated['email'],
            'password' => $validated['password'],
        ];

        if (! Auth::validate($credentials)) {
            $attemptedUser = User::query()->where('email', $credentials['email'])->first();

            SecurityLogger::log(
                'auth.failed',
                'A sign-in attempt failed credential verification.',
                'warning',
                $attemptedUser instanceof User ? $attemptedUser : null,
                ['attempted_email' => $credentials['email']],
            );

            return back()
                ->withErrors(['email' => 'The supplied credentials could not be verified.'])
                ->onlyInput('email');
        }

        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user instanceof User) {
            SecurityLogger::log(
                'auth.failed',
                'A sign-in attempt could not resolve an account.',
                'warning',
                null,
                ['attempted_email' => $credentials['email']],
            );

            return back()
                ->withErrors(['email' => 'The supplied credentials could not be verified.'])
                ->onlyInput('email');
        }

        $remember = $request->boolean('remember');
        $previousUserId = $request->session()->get('two_factor.user_id');

        if (is_string($previousUserId)) {
            Cache::forget('2fa_email_otp:'.$previousUserId);
        }

        $request->session()->forget([
            'two_factor.user_id',
            'two_factor.remember',
            'two_factor.started_at',
        ]);

        if ($user->hasEnabledTwoFactor()) {
            $intendedUrl = $request->session()->get('url.intended');
            $request->session()->regenerate();
            if (is_string($intendedUrl)) {
                $request->session()->put('url.intended', $intendedUrl);
            }
            $request->session()->put([
                'two_factor.user_id' => (string) $user->getKey(),
                'two_factor.remember' => $remember,
                'two_factor.started_at' => now()->timestamp,
            ]);

            if ($user->two_factor_method === 'email') {
                try {
                    $emailCodes->send($user, 'login');
                } catch (Throwable $exception) {
                    report($exception);
                    $request->session()->forget([
                        'two_factor.user_id',
                        'two_factor.remember',
                        'two_factor.started_at',
                    ]);

                    return back()
                        ->withErrors(['email' => 'The verification email could not be sent. Please try again.'])
                        ->onlyInput('email');
                }
            }

            return to_route('two-factor.challenge');
        }

        Auth::login($user, $remember);
        $request->session()->regenerate();
        SecurityLogger::log('auth.login', 'Operator authenticated successfully.', 'info', $user, [
            'method' => 'password',
        ]);

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        $revokedTokenCount = 0;

        if ($user instanceof User) {
            $revokedTokenCount = DB::transaction(function () use ($user): int {
                $userTokenIds = Token::query()
                    ->where('user_id', $user->getKey())
                    ->select('id');

                RefreshToken::query()
                    ->whereIn('access_token_id', $userTokenIds)
                    ->where('revoked', false)
                    ->update(['revoked' => true]);

                $revokedAccessTokens = Token::query()
                    ->where('user_id', $user->getKey())
                    ->where('revoked', false)
                    ->update(['revoked' => true]);

                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))
                        ->table(config('session.table'))
                        ->where('user_id', $user->getKey())
                        ->delete();
                }

                return $revokedAccessTokens;
            });

            SecurityLogger::log(
                'auth.global_logout',
                'Operator signed out globally and active OAuth credentials were revoked.',
                'info',
                $user,
                ['revoked_access_token_count' => $revokedTokenCount],
            );
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
