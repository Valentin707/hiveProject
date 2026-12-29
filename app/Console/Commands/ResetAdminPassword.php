<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RevokeUserSessionsAndTokens;
use App\Services\SecurityLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

#[Signature('hive:reset-admin {--reset-2fa : Clear the admin account two-factor configuration}')]
#[Description('Reset the password for an administrator account.')]
class ResetAdminPassword extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(RevokeUserSessionsAndTokens $credentialRevoker): int
    {
        $email = trim($this->ask('Admin email address'));
        $user = User::query()
            ->where('email', $email)
            ->where('role', User::ROLE_ADMIN)
            ->first();

        if (! $user instanceof User) {
            $this->error('No administrator account was found for that email address.');

            return self::FAILURE;
        }

        $password = $this->secret('New admin password');
        $passwordConfirmation = $this->secret('Confirm new admin password');
        $validator = Validator::make([
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'password' => ['required', 'string', 'confirmed', Password::min(12)],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first('password'));

            return self::FAILURE;
        }

        $attributes = ['password' => $password];

        if ($this->option('reset-2fa')) {
            $attributes += [
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ];
        }

        $user->forceFill($attributes)->save();
        $credentialRevoker->revoke($user);

        SecurityLogger::log(
            'cli_admin_reset',
            'An administrator password was reset through the console failsafe command.',
            'critical',
            $user,
            ['two_factor_reset' => $this->option('reset-2fa')],
        );

        $this->info('Administrator password reset successfully.');

        return self::SUCCESS;
    }
}
