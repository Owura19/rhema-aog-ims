<x-guest-layout>
    <x-slot:title>Verify email</x-slot:title>
    <x-slot:heading>Verify your email</x-slot:heading>
    <x-slot:sub>{{ __('Thanks for signing up! Before getting started, could you verify your email address by clicking on the link we just emailed to you? If you didn\'t receive the email, we will gladly send you another.') }}</x-slot:sub>

    @if (session('status') == 'verification-link-sent')
        <div class="auth-status" role="status"><i class="fas fa-circle-check"></i> <span>{{ __('A new verification link has been sent to the email address you provided during registration.') }}</span></div>
    @endif

    <form method="POST" action="{{ route('verification.send') }}" data-auth-form>
        @csrf
        <button type="submit" class="auth-btn" data-loading="Sending…"><span data-label>Resend Verification Email</span></button>
    </form>

    <div class="auth-actions">
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="auth-link">{{ __('Log Out') }}</button>
        </form>
    </div>
</x-guest-layout>
