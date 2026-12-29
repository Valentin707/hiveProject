<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserCanAccessOAuthClient;
use App\Http\Middleware\ValidateOAuthAuthorizationRequest;
use App\Models\Passport\Client;
use App\Models\User;
use App\Services\SecurityLogger;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::useClientModel(Client::class);
        Passport::authorizationView('auth.oauth.authorize');
        Passport::tokensExpireIn(CarbonInterval::minutes(15));
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::personalAccessTokensExpireIn(CarbonInterval::minutes(15));
        Passport::clientCredentialsTokensExpireIn(CarbonInterval::minutes(15));

        Gate::define('admin', fn (User $user): bool => $user->role === User::ROLE_ADMIN);

        RateLimiter::for('login', function (Request $request): Limit {
            $key = Str::transliterate(
                Str::lower((string) $request->input('email', '')).'|'.$request->ip(),
            );

            return Limit::perMinute(5)
                ->by($key)
                ->response(fn (Request $request, array $headers): Response => $this->rateLimitResponse(
                    $headers,
                    'auth.rate_limited',
                ));
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            $userId = $request->session()->get('two_factor.user_id');
            $key = Str::transliterate((is_string($userId) ? $userId : 'unknown').'|'.$request->ip());

            return Limit::perMinute(5)
                ->by($key)
                ->response(function (Request $request, array $headers): Response {
                    $userId = $request->session()->get('two_factor.user_id');
                    $user = is_string($userId) ? User::query()->find($userId) : null;

                    return $this->rateLimitResponse(
                        $headers,
                        '2fa.rate_limited',
                        $user instanceof User ? $user : null,
                    );
                });
        });

        RateLimiter::for('password-recovery', function (Request $request): Limit {
            $key = Str::transliterate(
                Str::lower((string) $request->input('email', '')).'|'.$request->ip(),
            );

            return Limit::perMinute(5)
                ->by($key)
                ->response(fn (Request $request, array $headers): Response => $this->rateLimitResponse(
                    $headers,
                    'password.recovery_rate_limited',
                    User::query()->where('email', $request->input('email'))->first(),
                ));
        });

        $this->app->booted(function (): void {
            Route::getRoutes()
                ->getByName('passport.authorizations.authorize')
                ?->middleware([
                    ValidateOAuthAuthorizationRequest::class,
                    EnsureUserCanAccessOAuthClient::class,
                ]);
        });
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function rateLimitResponse(array $headers, string $event, ?User $user = null): Response
    {
        $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));

        SecurityLogger::log(
            $event,
            'An authentication request was blocked by the rate limiter.',
            'warning',
            $user,
            ['retry_after_seconds' => $retryAfter],
        );

        return response()->view('errors.429', [
            'retryAfter' => $retryAfter,
        ], 429, $headers);
    }
}
