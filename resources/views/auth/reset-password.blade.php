<x-guest-layout>
    <x-slot:title>Reset password</x-slot:title>
    <x-slot:heading>Choose a new password</x-slot:heading>
    <x-slot:sub>Enter your email and the new password you want to use.</x-slot:sub>

    <form method="POST" action="{{ route('password.store') }}" data-auth-form>
        @csrf

        <!-- Password Reset Token -->
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div class="auth-field">
            <label class="auth-label" for="email">Email</label>
            <input id="email" class="auth-input {{ $errors->has('email') ? 'is-invalid' : '' }}" type="email" name="email" value="{{ old('email', $request->email) }}" required autofocus autocomplete="username" aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}">
            @foreach ($errors->get('email') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password">New password</label>
            <div class="auth-pass">
                <input id="password" class="auth-input {{ $errors->has('password') ? 'is-invalid' : '' }}" type="password" name="password" required autocomplete="new-password" aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}">
                <button type="button" class="auth-eye" data-toggle-password="password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye"></i></button>
            </div>
            @foreach ($errors->get('password') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password_confirmation">Confirm password</label>
            <div class="auth-pass">
                <input id="password_confirmation" class="auth-input {{ $errors->has('password_confirmation') ? 'is-invalid' : '' }}" type="password" name="password_confirmation" required autocomplete="new-password" aria-invalid="{{ $errors->has('password_confirmation') ? 'true' : 'false' }}">
                <button type="button" class="auth-eye" data-toggle-password="password_confirmation" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye"></i></button>
            </div>
            @foreach ($errors->get('password_confirmation') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <button type="submit" class="auth-btn" data-loading="Saving…"><span data-label>Reset Password</span></button>
    </form>
</x-guest-layout>
