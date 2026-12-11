<x-guest-layout>
    <x-slot:title>Forgot password</x-slot:title>
    <x-slot:heading>Forgot your password?</x-slot:heading>
    <x-slot:sub>{{ __('No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.') }}</x-slot:sub>

    @if (session('status'))
        <div class="auth-status" role="status"><i class="fas fa-circle-check"></i> <span>{{ session('status') }}</span></div>
    @endif

    <form method="POST" action="{{ route('password.email') }}" data-auth-form>
        @csrf

        <div class="auth-field">
            <label class="auth-label" for="email">Email</label>
            <input id="email" class="auth-input {{ $errors->has('email') ? 'is-invalid' : '' }}" type="email" name="email" value="{{ old('email') }}" required autofocus aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}">
            @foreach ($errors->get('email') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <button type="submit" class="auth-btn" data-loading="Sending…"><span data-label>Email Password Reset Link</span></button>
    </form>

    <div class="auth-note"><a class="auth-link" href="{{ route('login') }}">Back to sign in</a></div>
</x-guest-layout>
