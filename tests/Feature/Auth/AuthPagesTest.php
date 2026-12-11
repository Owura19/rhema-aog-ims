<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/** The sign-in pages share one self-contained split layout. Presentation only: fields, routes and messages are the same. */
class AuthPagesTest extends TestCase
{
    use RefreshDatabase;

    private const TAGLINE = 'Managing members, giving, attendance, and church operations — all in one place.';
    private const VERSE = 'Let all things be done decently and in order.';

    // ── login ────────────────────────────────────────────────

    public function test_the_login_page_has_the_same_fields_the_forgot_link_the_tagline_and_the_verse(): void
    {
        $page = $this->get('/login')->assertOk();

        $page->assertSee('name="email"', false)->assertSee('name="password"', false)
            ->assertSee('type="email"', false)->assertSee('type="password"', false)
            ->assertSee('autocomplete="username"', false)->assertSee('autocomplete="current-password"', false)
            ->assertSee('autofocus', false)
            ->assertSee('action="' . route('login') . '"', false)
            ->assertSee('href="' . route('password.request') . '"', false)
            ->assertSee('for="email"', false)->assertSee('for="password"', false)
            ->assertSee('Rhema Assembly of God')->assertSee(self::TAGLINE)->assertSee(self::VERSE)->assertSee('1 Corinthians 14:40')
            ->assertSee('data-toggle-password="password"', false)->assertSee('aria-label="Show password"', false)
            ->assertSee('data-loading=', false);
    }

    public function test_the_login_page_has_no_google_button_no_social_icons_no_home_members_text_and_no_remember_me(): void
    {
        $page = $this->get('/login')->assertOk();

        $page->assertDontSee('Google')->assertDontSee('fa-google', false)->assertDontSee('fa-facebook', false)
            ->assertDontSee('fa-x-twitter', false)->assertDontSee('fa-linkedin', false)->assertDontSee('fa-instagram', false)
            ->assertDontSee('class="join"', false)->assertDontSee('>Home<', false)
            ->assertDontSee('name="remember"', false)->assertDontSee('type="checkbox"', false);
    }

    public function test_the_layout_is_self_contained_and_leaves_a_slot_for_a_photo_unset(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('/build/', $html, 'no Vite assets');
        $this->assertStringNotContainsString('tailwind', strtolower($html));
        $this->assertStringContainsString('fonts.googleapis.com/css2?family=Inter', $html);
        $this->assertStringContainsString('font-awesome/6.5.0', $html);
        $this->assertStringContainsString('var(--brand-image, none)', $html);
        $this->assertStringNotContainsString('--brand-image:', preg_replace('/\/\*.*?\*\//s', '', $html), 'the photo is not set yet');
        $this->assertStringContainsString('@media (max-width: 860px)', $html, 'the brand panel becomes a strip on phones');
    }

    public function test_a_valid_sign_in_goes_to_the_dashboard(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticated();
    }

    public function test_a_wrong_password_shows_the_same_error_and_keeps_the_email(): void
    {
        $user = User::factory()->create();

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => trans('auth.failed')]);
        $this->assertGuest();

        $this->followingRedirects()->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSee(trans('auth.failed'))->assertSee('class="auth-error"', false)->assertSee('is-invalid', false)
            ->assertSee('value="' . $user->email . '"', false);
    }

    public function test_a_missing_password_shows_the_required_message_on_the_password_field(): void
    {
        $this->followingRedirects()->from('/login')->post('/login', ['email' => 'someone@example.com', 'password' => ''])
            ->assertSee(trans('validation.required', ['attribute' => 'password']));
    }

    public function test_the_status_message_still_shows_on_the_login_page(): void
    {
        $this->withSession(['status' => 'Your password has been reset.'])->get('/login')
            ->assertOk()->assertSee('class="auth-status"', false)->assertSee('Your password has been reset.');
    }

    // ── the other sign-in pages ──────────────────────────────

    public function test_forgot_password_renders_with_the_same_field_and_route(): void
    {
        $this->get('/forgot-password')->assertOk()
            ->assertSee('action="' . route('password.email') . '"', false)->assertSee('name="email"', false)->assertSee('autofocus', false)
            ->assertSee('Email Password Reset Link')->assertSee('href="' . route('login') . '"', false)->assertSee(self::VERSE);
    }

    public function test_reset_password_renders_with_its_token_and_fields(): void
    {
        $this->get('/reset-password/abc123?email=a@example.com')->assertOk()
            ->assertSee('action="' . route('password.store') . '"', false)
            ->assertSee('name="token" value="abc123"', false)
            ->assertSee('name="email"', false)->assertSee('value="a@example.com"', false)
            ->assertSee('name="password"', false)->assertSee('name="password_confirmation"', false)
            ->assertSee('autocomplete="new-password"', false)->assertSee('Reset Password')
            ->assertSee('data-toggle-password="password_confirmation"', false);
    }

    public function test_confirm_password_renders_for_a_signed_in_user(): void
    {
        $this->actingAs(User::factory()->create())->get('/confirm-password')->assertOk()
            ->assertSee('action="' . route('password.confirm') . '"', false)->assertSee('name="password"', false)
            ->assertSee('autocomplete="current-password"', false)->assertSee('Confirm');
    }

    public function test_verify_email_renders_for_an_unverified_user_with_resend_and_log_out(): void
    {
        $this->actingAs(User::factory()->unverified()->create())->get(route('verification.notice'))->assertOk()
            ->assertSee('action="' . route('verification.send') . '"', false)->assertSee('Resend Verification Email')
            ->assertSee('action="' . route('logout') . '"', false)->assertSee('Log Out');

        $this->actingAs(User::factory()->unverified()->create())->withSession(['status' => 'verification-link-sent'])->get(route('verification.notice'))
            ->assertSee('A new verification link has been sent');
    }

    public function test_the_register_page_renders_in_the_same_layout_even_though_it_has_no_route(): void
    {
        $this->assertFalse(Route::has('register'), 'registration stays switched off');

        // Give the page the route it names, for this test only
        Route::post('register', fn () => null)->name('register');
        Route::getRoutes()->refreshNameLookups();

        $this->view('auth.register', ['errors' => new ViewErrorBag])
            ->assertSee('name="name"', false)->assertSee('name="email"', false)->assertSee('name="password"', false)
            ->assertSee('name="password_confirmation"', false)->assertSee('autocomplete="new-password"', false)
            ->assertSee('Register')->assertSee('class="auth"', false)->assertSee(self::TAGLINE);
    }

    public function test_every_sign_in_page_uses_the_one_shared_layout(): void
    {
        $user = User::factory()->create();
        foreach (['/login', '/forgot-password', '/reset-password/t'] as $url) {
            $this->get($url)->assertOk()->assertSee('class="auth-brand"', false)->assertSee('class="auth-main"', false);
        }
        $this->actingAs($user)->get('/confirm-password')->assertOk()->assertSee('class="auth-brand"', false);
    }
}
