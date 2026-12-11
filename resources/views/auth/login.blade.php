<x-guest-layout>
    <x-slot:title>Sign in</x-slot:title>
    <x-slot:heading>Welcome back</x-slot:heading>
    <x-slot:sub>Sign in to Rhema IMS</x-slot:sub>

    @if (session('status'))
        <div class="auth-status" role="status"><i class="fas fa-circle-check"></i> <span>{{ session('status') }}</span></div>
    @endif

    <form method="POST" action="{{ route('login') }}" data-auth-form>
        @csrf

        <div class="auth-field">
            <label class="auth-label" for="email">Email</label>
            <input id="email" class="auth-input {{ $errors->has('email') ? 'is-invalid' : '' }}" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}">
            @foreach ($errors->get('email') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password">Password</label>
            <div class="auth-pass">
                <input id="password" class="auth-input {{ $errors->has('password') ? 'is-invalid' : '' }}" type="password" name="password" required autocomplete="current-password" aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}">
                <button type="button" class="auth-eye" data-toggle-password="password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye"></i></button>
            </div>
            @foreach ($errors->get('password') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        @if (Route::has('password.request'))
            <div class="auth-row"><a class="auth-link" href="{{ route('password.request') }}">Forgot password?</a></div>
        @endif

        <button type="submit" class="auth-btn" data-loading="Signing in…"><span data-label>Sign in</span></button>
    </form>

    <div class="auth-note">Members are added by the church admin. Contact your admin if you need access.</div>
</x-guest-layout>
