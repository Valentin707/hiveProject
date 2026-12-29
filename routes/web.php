<?php

use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\ClusterHealthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TwoFactorChallengeController;
use App\Http\Controllers\TwoFactorSettingsController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login')->name('login.store');
    Route::get('/password/recovery', [PasswordRecoveryController::class, 'show'])->name('password.recovery');
    Route::post('/password/recovery', [PasswordRecoveryController::class, 'store'])->middleware('throttle:password-recovery')->name('password.recovery.store');
    Route::get('/2fa/challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/2fa/challenge', [TwoFactorChallengeController::class, 'verify'])->middleware('throttle:two-factor')->name('two-factor.verify');
    Route::post('/2fa/challenge/email', [TwoFactorChallengeController::class, 'sendEmailCode'])->middleware('throttle:two-factor')->name('two-factor.challenge.email');
});

Route::middleware(['auth', 'auth.session'])->group(function (): void {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/cluster/health', ClusterHealthController::class)->name('cluster.health');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::patch('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile.update');
    Route::put('/settings/password', [SettingsController::class, 'updatePassword'])->name('settings.password.update');
    Route::post('/settings/password-recovery-codes', [SettingsController::class, 'generatePasswordRecoveryCodes'])
        ->middleware('throttle:5,1')
        ->name('settings.password-recovery-codes');
    Route::delete('/settings/tokens/{tokenId}', [SettingsController::class, 'revokeToken'])->name('settings.tokens.revoke');
    Route::post('/settings/2fa/enable', [TwoFactorSettingsController::class, 'enable'])->middleware('throttle:5,1')->name('settings.2fa.enable');
    Route::post('/settings/2fa/confirm', [TwoFactorSettingsController::class, 'confirm'])->middleware('throttle:5,1')->name('settings.2fa.confirm');
    Route::post('/settings/2fa/recovery-codes', [TwoFactorSettingsController::class, 'regenerateRecoveryCodes'])->middleware('throttle:5,1')->name('settings.2fa.recovery-codes');
    Route::post('/settings/2fa/disable', [TwoFactorSettingsController::class, 'disable'])->middleware('throttle:5,1')->name('settings.2fa.disable');

    Route::middleware('can:admin')->group(function (): void {
        Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::delete('/audit-logs/prune', [AuditLogController::class, 'prune'])->name('audit-logs.prune');

        Route::get('/applications', [ApplicationController::class, 'index'])->name('applications.index');
        Route::post('/applications', [ApplicationController::class, 'store'])->name('applications.store');
        Route::put('/applications/{application}', [ApplicationController::class, 'update'])->name('applications.update');
        Route::delete('/applications/{application}', [ApplicationController::class, 'destroy'])->name('applications.destroy');
        Route::patch('/applications/{application}/toggle', [ApplicationController::class, 'toggle'])->name('applications.toggle');
        Route::post('/applications/{application}/rotate-secret', [ApplicationController::class, 'rotateSecret'])->name('applications.rotate-secret');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])->name('users.role.update');
        Route::put('/users/{user}/applications', [UserController::class, 'updateApplications'])->name('users.applications.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
