<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

class RevokeUserSessionsAndTokens
{
    public function revoke(User $user): int
    {
        return DB::transaction(function () use ($user): int {
            $userTokenIds = Token::query()
                ->where('user_id', $user->getKey())
                ->select('id');

            RefreshToken::query()
                ->whereIn('access_token_id', $userTokenIds)
                ->where('revoked', false)
                ->update(['revoked' => true]);

            $revokedTokens = Token::query()
                ->where('user_id', $user->getKey())
                ->where('revoked', false)
                ->update(['revoked' => true]);

            if (config('session.driver') === 'database') {
                $sessions = DB::connection(config('session.connection'))
                    ->table(config('session.table'))
                    ->where('user_id', $user->getKey())
                    ->delete();
            }

            return $revokedTokens;
        });
    }
}
