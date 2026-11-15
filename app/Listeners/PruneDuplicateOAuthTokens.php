<?php

namespace App\Listeners;

use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Token;

class PruneDuplicateOAuthTokens
{
    public function handle(AccessTokenCreated $event): void
    {
        if ($event->userId === null) {
            return;
        }

        Token::query()
            ->where('user_id', $event->userId)
            ->where('client_id', $event->clientId)
            ->where('id', '!=', $event->tokenId)
            ->where('revoked', false)
            ->update(['revoked' => true]);
    }
}
