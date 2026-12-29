<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0a0a0c">
    <title>Password Recovery | Hive</title>
    @vite('resources/js/login.js')
</head>
<body>
    <canvas id="login-grid" aria-hidden="true"></canvas>
    <main>
        <p class="eyebrow">Hive // Identity Core</p>
        <h1>Recover Access</h1>
        <p class="intro">Use one saved recovery code to set a new password. Your existing two-factor authentication remains enabled.</p>

        @if ($errors->any())
            <p class="error" role="alert">{{ $errors->first() }}</p>
        @endif

        <form method="POST" action="{{ route('password.recovery.store') }}">
            @csrf
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>

            <label for="recovery_code">Recovery code</label>
            <input id="recovery_code" name="recovery_code" type="text" autocomplete="one-time-code" placeholder="XXXX-XXXX-XXXX" pattern="[A-Za-z0-9]{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}" maxlength="14" required>

            <label for="new_password">New password</label>
            <input id="new_password" name="new_password" type="password" autocomplete="new-password" required>

            <label for="new_password_confirmation">Confirm new password</label>
            <input id="new_password_confirmation" name="new_password_confirmation" type="password" autocomplete="new-password" required>

            <button type="submit">Reset password</button>
        </form>

        <a class="recovery-link" href="{{ route('login') }}">Return to sign in</a>
        <p class="footer">CENTRAL AUTHORIZATION GATEWAY</p>
    </main>
</body>
</html>
