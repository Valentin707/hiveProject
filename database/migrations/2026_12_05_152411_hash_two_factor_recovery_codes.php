<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        User::query()
            ->whereNotNull('two_factor_recovery_codes')
            ->chunkById(100, function (EloquentCollection $users): void {
                foreach ($users as $user) {
                    $recoveryCodes = $user->two_factor_recovery_codes;

                    if (! is_array($recoveryCodes)) {
                        continue;
                    }

                    $hashedRecoveryCodes = array_map(static function (mixed $recoveryCode): mixed {
                        if (! is_string($recoveryCode)) {
                            return $recoveryCode;
                        }

                        $hashInfo = password_get_info($recoveryCode);

                        if (($hashInfo['algoName'] ?? 'unknown') !== 'unknown') {
                            return $recoveryCode;
                        }

                        return Hash::make(strtoupper(trim($recoveryCode)));
                    }, $recoveryCodes);

                    if ($recoveryCodes !== $hashedRecoveryCodes) {
                        $user->forceFill(['two_factor_recovery_codes' => $hashedRecoveryCodes])->save();
                    }
                }
            }, 'id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Hashed two-factor recovery codes cannot be safely reversed.');
    }
};
