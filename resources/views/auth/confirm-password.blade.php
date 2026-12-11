<x-guest-layout>
    <x-slot:title>Confirm password</x-slot:title>
    <x-slot:heading>Confirm your password</x-slot:heading>
    <x-slot:sub>{{ __('This is a secure area of the application. Please confirm your password before continuing.') }}</x-slot:sub>

    <form method="POST" action="{{ route('password.confirm') }}" data-auth-form>
        @csrf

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

        <button type="submit" class="auth-btn" data-loading="Confirming…"><span data-label>Confirm</span></button>
    </form>
</x-guest-layout>
