<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0a0a0c">
    <title>Verify Identity | Hive</title>
    @vite('resources/js/two-factor-challenge.js')
</head>
<body>
    <main>
        <p class="eyebrow">Hive // Secondary Verification</p>
        <h1>Verify Operator</h1>
        <p class="intro">
            @if ($method === 'email')
                Enter the six-digit code sent to <strong>{{ $email }}</strong> to continue.
            @else
                Enter the current six-digit code from your authenticator app to continue.
            @endif
        </p>

        @if ($errors->any())
            <p class="error" role="alert">{{ $errors->first() }}</p>
        @endif
        @if (session('status'))
            <p class="status" role="status">{{ session('status') }}</p>
        @endif

        <div class="mode-switch" role="group" aria-label="Verification method">
            <button type="button" class="mode-button is-active" data-challenge-mode="code" aria-pressed="true">Verification code</button>
            <button type="button" class="mode-button" data-challenge-mode="recovery" aria-pressed="false">Recovery code</button>
        </div>

        <form method="POST" action="{{ route('two-factor.verify') }}" class="challenge-form">
            @csrf
            <div id="code-panel" class="challenge-field">
                <label for="code">{{ $method === 'email' ? 'Email passcode' : 'Authenticator passcode' }}</label>
                <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus>
            </div>
            <div id="recovery-panel" class="challenge-field" hidden>
                <label for="recovery_code">Emergency recovery code</label>
                <input id="recovery_code" name="recovery_code" type="text" autocomplete="off" autocapitalize="characters" maxlength="64" disabled>
            </div>
            <button type="submit">Verify and Continue</button>
        </form>

        <form method="POST" action="{{ route('two-factor.challenge.email') }}" class="resend-form">
            @csrf
            <button type="submit">Send a backup code to email</button>
        </form>

        <p class="footer">CENTRAL AUTHORIZATION GATEWAY</p>
    </main>
</body>
</html>
