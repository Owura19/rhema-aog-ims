<x-guest-layout>
    <x-slot:title>Register</x-slot:title>
    <x-slot:heading>Create an account</x-slot:heading>

    <form method="POST" action="{{ route('register') }}" data-auth-form>
        @csrf

        <div class="auth-field">
            <label class="auth-label" for="name">Name</label>
            <input id="name" class="auth-input {{ $errors->has('name') ? 'is-invalid' : '' }}" type="text" name="name" value="{{ old('name') }}" required autofocus autocomplete="name" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}">
            @foreach ($errors->get('name') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <div class="auth-field">
            <label class="auth-label" for="email">Email</label>
            <input id="email" class="auth-input {{ $errors->has('email') ? 'is-invalid' : '' }}" type="email" name="email" value="{{ old('email') }}" required autocomplete="username" aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}">
            @foreach ($errors->get('email') as $message)
                <div class="auth-error" role="alert"><i class="fas fa-circle-exclamation"></i><span>{{ $message }}</span></div>
            @endforeach
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password">Password</label>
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

        <button type="submit" class="auth-btn" data-loading="Registering…"><span data-label>Register</span></button>
    </form>

    <div class="auth-note"><a class="auth-link" href="{{ route('login') }}">Already registered?</a></div>
</x-guest-layout>
