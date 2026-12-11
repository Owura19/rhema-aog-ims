<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title . ' — ' : '' }}{{ config('app.name') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    {{-- Self-contained: no Vite, no Tailwind. Every sign-in page (login, forgot, reset, confirm, register, verify) uses this one layout. --}}
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { font-family: 'Inter', system-ui, sans-serif; color: var(--ink); background: #fff; -webkit-font-smoothing: antialiased; }
        :root {
            --navy: #1a3c5e;
            --navy-light: #234d78;
            --navy-deep: #0f2540;
            --gold: #e8a020;
            --gold-ring: rgba(232, 160, 32, .38);
            --ink: #1e293b;
            --muted: #64748b;
            --line: #e2e8f0;
            --field: #cbd5e1;
            --danger: #dc2626;
        }

        .auth { display: grid; grid-template-columns: 1fr 1fr; min-height: 100vh; }

        /* ── Left: the brand panel ────────────────────────────────────────
           To add a photo later, set --brand-image on .auth-brand, e.g.
             <aside class="auth-brand" style="--brand-image: url('/images/church.jpg')">
           and optionally --brand-image-opacity (default .35). Nothing else changes. */
        .auth-brand {
            position: relative; overflow: hidden; color: #fff;
            background: linear-gradient(155deg, var(--navy) 0%, var(--navy-deep) 100%);
            padding: 48px 56px; display: flex; flex-direction: column; justify-content: space-between;
        }
        .auth-brand::before {
            content: ''; position: absolute; inset: 0; z-index: 0;
            background-image: var(--brand-image, none); background-size: cover; background-position: center;
            opacity: var(--brand-image-opacity, .35);
        }
        .auth-brand::after {
            content: ''; position: absolute; inset: 0; z-index: 0;
            background: radial-gradient(circle at 15% 10%, rgba(255,255,255,.07), transparent 45%);
        }
        .auth-brand > * { position: relative; z-index: 1; }
        .auth-mark { display: flex; align-items: center; gap: 14px; }
        .auth-mark-icon {
            width: 46px; height: 46px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
            border: 1.5px solid var(--gold); color: var(--gold); font-size: 20px; flex: 0 0 auto;
        }
        .auth-mark-name { font-family: 'Plus Jakarta Sans', sans-serif; font-weight: 800; font-size: 20px; letter-spacing: -.2px; line-height: 1.2; }
        .auth-mark-sub { font-size: 12px; color: rgba(255,255,255,.6); margin-top: 2px; }
        .auth-center { max-width: 440px; }
        .auth-line { width: 56px; height: 3px; border-radius: 3px; background: var(--gold); margin-bottom: 22px; }
        .auth-tagline { font-family: 'Plus Jakarta Sans', sans-serif; font-size: 30px; font-weight: 700; line-height: 1.25; letter-spacing: -.4px; margin: 0; }
        .auth-verse { margin: 32px 0 0; padding-left: 16px; border-left: 2px solid rgba(232,160,32,.7); color: rgba(255,255,255,.82); font-size: 15px; line-height: 1.6; font-style: italic; }
        .auth-verse cite { display: block; margin-top: 8px; font-style: normal; font-size: 12.5px; color: var(--gold); letter-spacing: .3px; }
        .auth-foot { font-size: 12px; color: rgba(255,255,255,.45); }

        /* ── Right: the form on white ─────────────────────────────────── */
        .auth-main { background: #fff; display: flex; align-items: center; justify-content: center; padding: 40px 28px; }
        .auth-card { width: 100%; max-width: 400px; }
        .auth-card h1 { font-family: 'Plus Jakarta Sans', sans-serif; font-size: 30px; font-weight: 800; letter-spacing: -.6px; color: var(--navy); margin: 0 0 6px; }
        .auth-sub { color: var(--muted); font-size: 14px; line-height: 1.55; margin: 0 0 26px; }
        .auth-field { margin-bottom: 16px; }
        .auth-label { display: block; font-size: 13px; font-weight: 600; color: var(--ink); margin-bottom: 6px; }
        .auth-input {
            width: 100%; height: 46px; padding: 0 14px; font: inherit; font-size: 14.5px; color: var(--ink);
            background: #fff; border: 1.5px solid var(--field); border-radius: 10px; outline: none;
            transition: border-color .15s, box-shadow .15s;
        }
        .auth-input:hover { border-color: #94a3b8; }
        .auth-input:focus { border-color: var(--navy); box-shadow: 0 0 0 3px var(--gold-ring); }
        .auth-input.is-invalid { border-color: var(--danger); }
        .auth-input.is-invalid:focus { box-shadow: 0 0 0 3px rgba(220,38,38,.18); }
        .auth-pass { position: relative; }
        .auth-pass .auth-input { padding-right: 46px; }
        .auth-eye {
            position: absolute; top: 0; right: 0; width: 46px; height: 46px; display: flex; align-items: center; justify-content: center;
            background: none; border: none; border-radius: 10px; color: var(--muted); cursor: pointer; font-size: 15px;
        }
        .auth-eye:hover { color: var(--navy); }
        .auth-eye:focus-visible { outline: none; box-shadow: 0 0 0 3px var(--gold-ring); }
        .auth-error { display: flex; align-items: flex-start; gap: 6px; color: var(--danger); font-size: 13px; margin-top: 6px; line-height: 1.4; }
        .auth-error i { margin-top: 2px; font-size: 12px; }
        .auth-status {
            background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; border-radius: 10px;
            padding: 11px 14px; font-size: 13.5px; margin-bottom: 18px; display: flex; gap: 8px; align-items: flex-start;
        }
        .auth-btn {
            width: 100%; height: 48px; margin-top: 8px; display: inline-flex; align-items: center; justify-content: center; gap: 10px;
            background: var(--navy); color: #fff; border: none; border-radius: 10px; font: inherit; font-size: 15px; font-weight: 600;
            cursor: pointer; transition: background .15s; text-decoration: none;
        }
        .auth-btn:hover { background: var(--navy-light); }
        .auth-btn:focus-visible { outline: none; box-shadow: 0 0 0 3px var(--gold-ring), 0 0 0 1px var(--navy); }
        .auth-btn[aria-busy="true"] { opacity: .85; cursor: progress; }
        .auth-btn[aria-busy="true"]::before {
            content: ''; width: 16px; height: 16px; border-radius: 50%;
            border: 2px solid rgba(255,255,255,.4); border-top-color: #fff; animation: auth-spin .7s linear infinite;
        }
        @keyframes auth-spin { to { transform: rotate(360deg); } }
        .auth-row { display: flex; justify-content: flex-end; align-items: center; gap: 12px; margin: -4px 0 4px; font-size: 13px; }
        .auth-link { color: var(--navy); font-weight: 600; text-decoration: none; background: none; border: 0; border-bottom: 1.5px solid transparent; padding: 0; font-family: inherit; font-size: inherit; cursor: pointer; }
        .auth-link:hover { border-bottom-color: var(--gold); }
        .auth-link:focus-visible { outline: none; box-shadow: 0 0 0 3px var(--gold-ring); border-radius: 4px; }
        .auth-note { margin-top: 22px; font-size: 13px; color: var(--muted); text-align: center; line-height: 1.5; }
        .auth-actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 20px; flex-wrap: wrap; }
        .auth-actions form { margin: 0; }

        /* ── Phones and small tablets: the brand panel becomes a short navy strip above the form ── */
        @media (max-width: 860px) {
            .auth { grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
            .auth-brand { padding: 18px 22px; flex-direction: row; align-items: center; justify-content: flex-start; border-bottom: 3px solid var(--gold); }
            .auth-mark-icon { width: 38px; height: 38px; font-size: 17px; }
            .auth-mark-name { font-size: 17px; }
            .auth-center, .auth-foot, .auth-mark-sub { display: none; }
            .auth-main { align-items: flex-start; padding: 32px 22px 40px; }
            .auth-card h1 { font-size: 26px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .auth-btn[aria-busy="true"]::before { animation-duration: 2s; }
            .auth-input, .auth-btn { transition: none; }
        }
    </style>
</head>
<body>
<div class="auth">
    <aside class="auth-brand" aria-label="Rhema Assembly of God">
        <div class="auth-mark">
            <div class="auth-mark-icon" aria-hidden="true"><i class="fas fa-church"></i></div>
            <div>
                <div class="auth-mark-name">Rhema Assembly of God</div>
                <div class="auth-mark-sub">Information Management System</div>
            </div>
        </div>

        <div class="auth-center">
            <div class="auth-line" aria-hidden="true"></div>
            <p class="auth-tagline">Managing members, giving, attendance, and church operations — all in one place.</p>
            <blockquote class="auth-verse">
                Let all things be done decently and in order.
                <cite>1 Corinthians 14:40</cite>
            </blockquote>
        </div>

        <div class="auth-foot">&copy; {{ date('Y') }} Rhema Assembly of God</div>
    </aside>

    <main class="auth-main">
        <div class="auth-card">
            @isset($heading)<h1>{{ $heading }}</h1>@endisset
            @isset($sub)<p class="auth-sub">{{ $sub }}</p>@endisset

            {{ $slot }}
        </div>
    </main>
</div>

<script>
    // Show / hide a password: a button marked data-toggle-password controls the input it names.
    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.getAttribute('data-toggle-password'));
            if (!input) { return; }
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            button.querySelector('i').className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
            input.focus();
        });
    });

    // Loading state: once a valid form is sent the button shows a spinner and cannot be pressed twice.
    document.querySelectorAll('form[data-auth-form]').forEach(function (form) {
        form.addEventListener('submit', function () {
            if (!form.checkValidity()) { return; }
            var button = form.querySelector('button[type="submit"]');
            if (!button || button.getAttribute('aria-busy') === 'true') { return; }
            button.setAttribute('aria-busy', 'true');
            var text = button.querySelector('[data-label]');
            if (text && button.dataset.loading) { text.dataset.original = text.textContent; text.textContent = button.dataset.loading; }
            setTimeout(function () { button.disabled = true; }, 0);   // after the browser has collected the form
        });
    });
    // Coming back with the browser's Back button must not leave the button stuck.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        document.querySelectorAll('form[data-auth-form] button[type="submit"]').forEach(function (button) {
            button.removeAttribute('aria-busy'); button.disabled = false;
            var text = button.querySelector('[data-label]');
            if (text && text.dataset.original) { text.textContent = text.dataset.original; }
        });
    });
</script>
</body>
</html>
