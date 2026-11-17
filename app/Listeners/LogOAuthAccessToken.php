<?php

namespace App\Listeners;

use App\Models\Application;
use App\Models\Passport\Client;
use App\Models\User;
use App\Services\SecurityLogger;
use Laravel\Passport\Events\AccessTokenCreated;

class LogOAuthAccessToken
{
    /**
     * Handle the event.
     */
    public function handle(AccessTokenCreated $event): void
    {
        $application = Application::query()
            ->where('oauth_client_id', $event->clientId)
            ->first();
        $client = $application === null
            ? Client::query()->find($event->clientId)
            : null;
        $user = $event->userId === null
            ? null
            : User::query()->find($event->userId);
        $applicationName = $application?->name ?? $client?->name ?? 'Unknown OAuth client';

        SecurityLogger::log(
            'oauth.granted',
            "OAuth access granted to {$applicationName}.",
            'info',
            $user instanceof User ? $user : null,
            [
                'application_id' => $application?->getKey(),
                'application_name' => $applicationName,
                'client_id' => $event->clientId,
            ],
        );
    }
}
