@php
    $cookieAppearance = request()->cookie('appearance') ?? 'light';
    $isDarkInitial = $cookieAppearance === 'dark';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $isDarkInitial ? 'dark' : '' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="{{ $isDarkInitial ? '#2E2A26' : '#F9F6F1' }}">
    <title>@yield('code') · @yield('title') · MalonStays</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <script>
        (function() {
            try {
                var local = localStorage.getItem('appearance');
                var cookieMatch = document.cookie.match(/(?:^|; )appearance=([^;]*)/);
                var cookieVal = cookieMatch ? decodeURIComponent(cookieMatch[1]) : null;
                var appearance = local || cookieVal || 'light';
                var isDark = appearance === 'dark' || (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                if (isDark) {
                    document.documentElement.classList.add('dark');
                } else {
                    document.documentElement.classList.remove('dark');
                }
            } catch (e) {}
        })();
    </script>
    <style>
        :root {
            --bg: #F9F6F1;
            --card: #FFFFFF;
            --border: #E6D8C9;
            --fg: #2E2A26;
            --muted: #6E655D;
            --sage: #7A8166;
            --btn-bg: #2E2A26;
            --btn-fg: #F9F6F1;
            --btn-sec-bg: #F3ECE2;
        }
        html.dark {
            --bg: #24201D;
            --card: #2E2A26;
            --border: #463F39;
            --fg: #F9F6F1;
            --muted: #C5B6A6;
            --sage: #A4AC8B;
            --btn-bg: #E6D8C9;
            --btn-fg: #2E2A26;
            --btn-sec-bg: #3A342F;
        }
        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            padding: 0;
            min-height: 100%;
            background: var(--bg);
            color: var(--fg);
            font-family: 'Manrope', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .shell {
            min-height: 100svh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .card {
            width: 100%;
            max-width: 500px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 24px;
            padding: 40px 32px;
            text-align: center;
            box-shadow: 0 20px 56px -34px rgba(46, 42, 38, 0.25);
        }
        .brand-logo {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 24px;
            text-decoration: none;
        }
        .brand-logo img {
            height: 30px;
            width: auto;
            display: block;
        }
        .logo-dark { display: none !important; }
        html.dark .logo-light { display: none !important; }
        html.dark .logo-dark { display: block !important; }
        .mascot-visual {
            width: 152px;
            max-width: 100%;
            height: auto;
            margin: 0 auto 16px;
            display: block;
            filter: drop-shadow(0 10px 20px rgba(38, 31, 26, 0.12));
        }
        .code-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 14px;
            border-radius: 999px;
            background: var(--btn-sec-bg);
            border: 1px solid var(--border);
            color: var(--fg);
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-bottom: 16px;
        }
        .dot {
            width: 8px;
            height: 8px;
            border-radius: 999px;
            background: var(--sage);
        }
        h1 {
            margin: 0 0 12px;
            font-size: clamp(24px, 4vw, 30px);
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -0.02em;
        }
        p.message {
            margin: 0 0 28px;
            font-size: 15px;
            line-height: 1.6;
            color: var(--muted);
        }
        .actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 12px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 0 22px;
            border-radius: 999px;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            transition: opacity 150ms ease, transform 150ms ease;
        }
        .btn:hover { opacity: 0.9; }
        .btn:focus-visible { outline: 2px solid var(--sage); outline-offset: 2px; }
        .btn-primary {
            background: var(--btn-bg);
            color: var(--btn-fg);
        }
        .btn-secondary {
            background: var(--btn-sec-bg);
            color: var(--fg);
            border-color: var(--border);
        }
        .tagline {
            margin-top: 24px;
            font-size: 12px;
            color: var(--muted);
            letter-spacing: 0.03em;
        }
    </style>
</head>
<body>
    <main class="shell" role="main">
        <section class="card" aria-labelledby="error-heading">
            <a href="/" class="brand-logo" aria-label="MalonStays Home">
                <img src="/brand/malon/logos/logo-light.png" alt="MalonStays" class="logo-light">
                <img src="/brand/malon/logos/logo-dark.png" alt="MalonStays" class="logo-dark">
            </a>

            @hasSection('illustration')
                @yield('illustration')
            @endif

            <div class="code-pill">
                <span class="dot" aria-hidden="true"></span>
                <span>Error @yield('code')</span>
            </div>

            <h1 id="error-heading">@yield('title')</h1>
            <p class="message">@yield('message')</p>

            <div class="actions">
                <a href="/" class="btn btn-primary">Return to MalonStays</a>
                @yield('secondary_action')
            </div>

            <p class="tagline">MalonStays — Space for Every Story.</p>
        </section>
    </main>
</body>
</html>
