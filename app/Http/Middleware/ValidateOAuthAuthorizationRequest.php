<?php

namespace App\Http\Middleware;

use App\Models\Passport\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateOAuthAuthorizationRequest
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query('response_type') !== 'code') {
            return $next($request);
        }

        $clientId = $request->query('client_id');

        if (! is_string($clientId) || $clientId === '') {
            return $next($request);
        }

        $client = Client::query()->find($clientId);

        if (! $client instanceof Client) {
            return $next($request);
        }

        $redirectUri = $request->query('redirect_uri');
        $registeredRedirectUris = $client->redirect_uris;

        if (
            $request->query->has('redirect_uri')
            && (
                ! is_string($redirectUri)
                || $redirectUri === ''
                || ! is_array($registeredRedirectUris)
                || ! in_array($redirectUri, $registeredRedirectUris, true)
            )
        ) {
            return response('Invalid OAuth redirect URI.', Response::HTTP_BAD_REQUEST);
        }

        if (! $client->confidential()) {
            $codeChallenge = $request->query('code_challenge');
            $codeChallengeMethod = $request->query('code_challenge_method');

            if (
                ! is_string($codeChallenge)
                || $codeChallenge === ''
                || ! is_string($codeChallengeMethod)
                || $codeChallengeMethod !== 'S256'
            ) {
                return response('Public OAuth clients must use an S256 code challenge.', Response::HTTP_BAD_REQUEST);
            }
        }

        return $next($request);
    }
}
