<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0a0a0c">
    <title>Security Settings | The Hive Project</title>
    @vite('resources/css/settings.css')
</head>
<body>
    <main class="shell">
        <a class="return-link" href="{{ route('dashboard') }}">Return to Core</a>
        <p class="eyebrow">Identity Core // Operator Console</p>
        <h1>Security Settings</h1>
        <p class="lead">Manage your operator identity, credentials, and connected OAuth nodes.</p>

        @if (session('status'))
            <div class="alert" role="status">{{ session('status') }}</div>
        @endif

        <div class="panel-grid">
            <section class="panel" aria-labelledby="identity-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">01 // PROFILE</span>
                        <h2 id="identity-heading">Operator Identity</h2>
                        <p class="panel-copy">Update the identity attached to your central account.</p>
                    </div>
                </div>

                <form method="POST" action="{{ route('settings.profile.update') }}">
                    @csrf
                    @method('PATCH')

                    <div class="field">
                        <label for="name">Operator name</label>
                        <input id="name" name="name" type="text" value="{{ old('name', $user->name) }}" autocomplete="name" required>
                        @error('name') <span class="field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="field">
                        <label for="email">Email address</label>
                        <input id="email" name="email" type="email" value="{{ old('email', $user->email) }}" autocomplete="email" required>
                        @error('email') <span class="field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="field">
                        <label for="profile_current_password">Confirm current password to change email</label>
                        <input id="profile_current_password" name="current_password" type="password" autocomplete="current-password">
                        @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                    </div>

                    <button class="action" type="submit">Save identity</button>
                </form>
            </section>

            <section class="panel" aria-labelledby="password-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">02 // CREDENTIALS</span>
                        <h2 id="password-heading">Master Credentials</h2>
                        <p class="panel-copy">Changing your password disconnects other authenticated browser sessions.</p>
                    </div>
                </div>

                <form method="POST" action="{{ route('settings.password.update') }}">
                    @csrf
                    @method('PUT')

                    <div class="field">
                        <label for="current_password">Current password</label>
                        <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                        @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="field">
                        <label for="password">New password</label>
                        <input id="password" name="password" type="password" autocomplete="new-password" required>
                        @error('password') <span class="field-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="field">
                        <label for="password_confirmation">Confirm new password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                    </div>

                    <button class="action" type="submit">Rotate credentials</button>
                </form>
            </section>

            <section class="panel panel-wide" aria-labelledby="tokens-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">03 // FEDERATED ACCESS</span>
                        <h2 id="tokens-heading">Active OAuth Sessions / Connected Nodes</h2>
                        <p class="panel-copy">Revoke a node's access token and refresh token to terminate its OAuth session.</p>
                    </div>
                </div>

                @if ($tokens->isEmpty())
                    <p class="empty-state">No external sub-applications are currently authorized.</p>
                @else
                    <div class="token-wrap">
                        <table class="token-table">
                            <thead>
                                <tr>
                                    <th scope="col">Client</th>
                                    <th scope="col">Scopes</th>
                                    <th scope="col">Connected</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tokens as $token)
                                    <tr>
                                        <td><span class="client-name">{{ $token->client?->name ?? 'Unknown application' }}</span></td>
                                        <td>
                                            <div class="scope-list">
                                                @forelse (($token->scopes ?? []) as $scope)
                                                    <span class="scope">{{ $scope }}</span>
                                                @empty
                                                    <span class="scope">NO SCOPES</span>
                                                @endforelse
                                            </div>
                                        </td>
                                        <td class="token-date">{{ $token->created_at?->format('Y-m-d H:i') ?? 'Unknown' }}</td>
                                        <td>
                                            <form method="POST" action="{{ route('settings.tokens.revoke', ['tokenId' => $token->getKey()]) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button class="revoke-button" type="submit">Revoke</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <section class="panel panel-wide" aria-labelledby="two-factor-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">04 // SECONDARY VERIFICATION</span>
                        <h2 id="two-factor-heading">Two-Factor Authentication</h2>
                        <p class="panel-copy">A second verification factor will add another protection layer to this identity.</p>
                    </div>
                </div>

                @error('two_factor')
                    <div class="alert alert-error" role="alert">{{ $message }}</div>
                @enderror

                @if ($newRecoveryCodes)
                    <div class="recovery-panel" role="status">
                        <p class="panel-index">ONE-TIME DISPLAY // STORE THESE OFFLINE</p>
                        <h3>Emergency Recovery Codes</h3>
                        <p class="panel-copy">Each code can be used once. This list will disappear after you leave this page.</p>
                        <ul class="recovery-list">
                            @foreach ($newRecoveryCodes as $recoveryCode)
                                <li>{{ $recoveryCode }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($twoFactorEnabled)
                    <div class="security-state">
                        <span class="state-badge active">2FA PROTOCOL: ACTIVE</span>
                        <span class="state-badge method-badge">METHOD: {{ strtoupper($twoFactorMethod) }}</span>
                    </div>
                    <p class="schedule-note">Confirmed {{ $user->two_factor_confirmed_at->format('Y-m-d H:i') }}. Keep your recovery codes somewhere secure in case your primary factor is unavailable.</p>

                    <div class="security-actions">
                        <form method="POST" action="{{ route('settings.2fa.recovery-codes') }}" class="security-form">
                            @csrf
                            <h3>Regenerate Recovery Codes</h3>
                            <p class="panel-copy">This invalidates all previously issued recovery codes.</p>
                            <div class="field">
                                <label for="recovery_current_password">Confirm current password</label>
                                <input id="recovery_current_password" name="current_password" type="password" autocomplete="current-password" required>
                                @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <button class="action" type="submit">Generate new codes</button>
                        </form>

                        <form method="POST" action="{{ route('settings.2fa.disable') }}" class="security-form danger-panel">
                            @csrf
                            <h3>Disable Two-Factor Authentication</h3>
                            <p class="panel-copy">Your account will return to password-only authentication.</p>
                            <div class="field">
                                <label for="disable_current_password">Confirm current password</label>
                                <input id="disable_current_password" name="current_password" type="password" autocomplete="current-password" required>
                                @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <button class="danger-action" type="submit">Disable 2FA</button>
                        </form>
                    </div>
                @else
                    <div class="security-state">
                        <span class="state-badge">2FA PROTOCOL: STANDBY</span>
                        <span class="schedule-note">Choose an authentication method to begin enrollment.</span>
                    </div>

                    @if ($twoFactorSetupMethod === 'totp' && $twoFactorSetupQrSvg)
                        <div class="setup-panel">
                            <div>
                                <p class="panel-index">AUTHENTICATOR APP // PENDING</p>
                                <h3>Scan this QR code</h3>
                                <p class="panel-copy">Add the account to an authenticator app, then enter its current six-digit code below. Setup expires after ten minutes.</p>
                                <div class="secret-block">
                                    <span>MANUAL SETUP KEY</span>
                                    <code>{{ $twoFactorSetupSecret }}</code>
                                </div>
                            </div>
                            <div class="qr-code" aria-label="Authenticator setup QR code">{!! $twoFactorSetupQrSvg !!}</div>
                        </div>
                        <form method="POST" action="{{ route('settings.2fa.confirm') }}" class="confirm-form">
                            @csrf
                            <div class="field">
                                <label for="setup_totp_current_password">Confirm current password</label>
                                <input id="setup_totp_current_password" name="current_password" type="password" autocomplete="current-password" required>
                                @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <div class="field">
                                <label for="setup_totp_code">Authenticator code</label>
                                <input id="setup_totp_code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                                @error('code') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <button class="action" type="submit">Confirm and activate</button>
                        </form>
                    @elseif ($twoFactorSetupMethod === 'email')
                        <div class="setup-panel email-setup">
                            <div>
                                <p class="panel-index">EMAIL OTP // PENDING</p>
                                <h3>Verify email delivery</h3>
                                <p class="panel-copy">A six-digit confirmation code was sent to <strong>{{ $user->email }}</strong>. Setup expires after ten minutes.</p>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('settings.2fa.confirm') }}" class="confirm-form">
                            @csrf
                            <div class="field">
                                <label for="setup_email_current_password">Confirm current password</label>
                                <input id="setup_email_current_password" name="current_password" type="password" autocomplete="current-password" required>
                                @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <div class="field">
                                <label for="setup_email_code">Email confirmation code</label>
                                <input id="setup_email_code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                                @error('code') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <button class="action" type="submit">Confirm and activate</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('settings.2fa.enable') }}" class="enable-form">
                            @csrf
                            <div class="field">
                                <label for="setup_current_password">Confirm current password</label>
                                <input id="setup_current_password" name="current_password" type="password" autocomplete="current-password" required>
                                @error('current_password') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <div class="field">
                                <label for="two_factor_method">Authentication method</label>
                                <select id="two_factor_method" name="method" required>
                                    <option value="totp" @selected(old('method', 'totp') === 'totp')>Authenticator app (TOTP)</option>
                                    <option value="email" @selected(old('method') === 'email')>Email one-time passcode</option>
                                </select>
                                @error('method') <span class="field-error">{{ $message }}</span> @enderror
                            </div>
                            <button class="action" type="submit">Initialize 2FA enrollment</button>
                        </form>
                    @endif
                @endif
            </section>

            <section class="panel panel-wide" aria-labelledby="password-recovery-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">05 // ACCOUNT RECOVERY</span>
                        <h2 id="password-recovery-heading">One-Time Password Recovery Codes</h2>
                        <p class="panel-copy">Generate offline codes for password recovery when email access is unavailable. Each code works once.</p>
                    </div>
                </div>

                @if ($newPasswordRecoveryCodes)
                    @php($downloadCodes = implode("\n", $newPasswordRecoveryCodes))
                    <div class="recovery-panel" role="status">
                        <p class="panel-index">ONE-TIME DISPLAY // STORE THESE OFFLINE</p>
                        <h3>Save these recovery codes now</h3>
                        <p class="panel-copy">They will not be shown again. Generating a new set invalidates every code in the previous set.</p>
                        <ul class="recovery-list">
                            @foreach ($newPasswordRecoveryCodes as $recoveryCode)
                                <li>{{ $recoveryCode }}</li>
                            @endforeach
                        </ul>
                        <a class="action" href="data:text/plain;charset=utf-8,{{ rawurlencode($downloadCodes) }}" download="hive-password-recovery-codes.txt">Download codes</a>
                    </div>
                @endif

                @error('current_password')
                    <div class="alert alert-error" role="alert">{{ $message }}</div>
                @enderror

                <form method="POST" action="{{ route('settings.password-recovery-codes') }}" class="security-form">
                    @csrf
                    <div class="field">
                        <label for="password_recovery_current_password">Confirm current password</label>
                        <input id="password_recovery_current_password" name="current_password" type="password" autocomplete="current-password" required>
                    </div>
                    <button class="action" type="submit">Generate new recovery codes</button>
                </form>
            </section>

            <section class="panel panel-wide" aria-labelledby="telemetry-heading">
                <div class="panel-head">
                    <div>
                        <span class="panel-index">06 // ACCESS EVENTS</span>
                        <h2 id="telemetry-heading">Recent Access Telemetry</h2>
                        <p class="panel-copy">The latest authentication and security events associated with this operator account.</p>
                    </div>
                </div>

                @if ($securityLogs->isEmpty())
                    <p class="empty-state">No security events have been recorded for this account.</p>
                @else
                    <div class="telemetry-wrap">
                        <table class="telemetry-table">
                            <thead>
                                <tr>
                                    <th scope="col">Timestamp</th>
                                    <th scope="col">Event</th>
                                    <th scope="col">Severity</th>
                                    <th scope="col">IP Address</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($securityLogs as $securityLog)
                                    <tr>
                                        <td class="telemetry-date">{{ $securityLog->created_at?->format('Y-m-d H:i:s') ?? 'Unknown' }}</td>
                                        <td>{{ $securityLog->description }}</td>
                                        <td><span class="severity-badge severity-{{ $securityLog->severity }}">{{ strtoupper($securityLog->severity) }}</span></td>
                                        <td class="telemetry-ip">{{ $securityLog->ip_address ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        </div>
    </main>
</body>
</html>
