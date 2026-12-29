<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordRecoveryCodes
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * @return array<int, string>
     */
    public function generate(): array
    {
        return array_map(function (): string {
            $characters = [];

            for ($index = 0; $index < 12; $index++) {
                $characters[] = self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }

            return implode('-', str_split(implode('', $characters), 4));
        }, range(1, 8));
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<int, string>
     */
    public function hash(array $codes): array
    {
        return array_map(
            static fn (string $code): string => Hash::make(str_replace('-', '', $code)),
            $codes,
        );
    }

    public function resetPassword(string $email, string $recoveryCode, string $password): ?User
    {
        $normalizedCode = Str::upper(str_replace('-', '', $recoveryCode));

        return DB::transaction(function () use ($email, $normalizedCode, $password): ?User {
            $user = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if (! $user instanceof User) {
                return null;
            }

            $codes = $user->password_recovery_codes ?? [];

            foreach ($codes as $index => $hashedCode) {
                if (! is_string($hashedCode) || ! Hash::check($normalizedCode, $hashedCode)) {
                    continue;
                }

                unset($codes[$index]);
                $user->forceFill([
                    'password' => $password,
                    'password_recovery_codes' => array_values($codes),
                    'remember_token' => Str::random(60),
                ])->save();

                return $user;
            }

            return null;
        });
    }
}
