<?php

namespace App\Http\Middleware;

use App\Models\Application;
use App\Models\User;
use App\Services\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserCanAccessOAuthClient
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $clientId = $request->query('client_id');

        if (! $user instanceof User || ! is_string($clientId) || $clientId === '') {
            return $next($request);
        }

        $application = Application::query()
            ->where('oauth_client_id', $clientId)
            ->first();

        if (
            $application instanceof Application
            && (! $application->is_active || ! $user->canAccessApplication($application))
        ) {
            SecurityLogger::log(
                'oauth.denied',
                "Blocked unauthorized access to {$application->name}.",
                'critical',
                $user,
                [
                    'application_id' => $application->getKey(),
                    'application_name' => $application->name,
                    'client_id' => $clientId,
                ],
            );

            return response()->view('errors.403', [], 403);
        }

        return $next($request);
    }
}
