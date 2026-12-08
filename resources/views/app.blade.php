@php
    $cookieAppearance = request()->cookie('appearance') ?? 'light';
    $isDarkInitial = $cookieAppearance === 'dark';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $isDarkInitial ? 'dark' : '' }}" style="{{ $isDarkInitial ? 'color-scheme: dark;' : '' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="{{ $isDarkInitial ? '#2E2A26' : '#F9F6F1' }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="MalonStays">
        <link rel="manifest" href="/manifest.webmanifest">

        <script>
            (function() {
                try {
                    var local = localStorage.getItem('appearance');
                    var cookieMatch = document.cookie.match(/(?:^|; )appearance=([^;]*)/);
                    var cookieVal = cookieMatch ? decodeURIComponent(cookieMatch[1]) : null;
                    var appearance = local || cookieVal || 'light';
                    var isDark = appearance === 'dark' || (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                    var root = document.documentElement;
                    if (isDark) {
                        root.classList.add('dark');
                        root.style.colorScheme = 'dark';
                    } else {
                        root.classList.remove('dark');
                        root.style.colorScheme = 'light';
                    }
                    var meta = document.querySelector('meta[name="theme-color"]');
                    if (meta) {
                        meta.setAttribute('content', isDark ? '#2E2A26' : '#F9F6F1');
                    }
                } catch (e) {}
            })();
        </script>

        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" type="image/png" href="/favicon-light.png" media="(prefers-color-scheme: light)">
        <link rel="icon" type="image/png" sizes="48x48" href="/favicon-light-48x48.png" media="(prefers-color-scheme: light)">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-light-32x32.png" media="(prefers-color-scheme: light)">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-light-16x16.png" media="(prefers-color-scheme: light)">
        <link rel="icon" type="image/png" href="/favicon-dark.png" media="(prefers-color-scheme: dark)">
        <link rel="icon" type="image/png" sizes="48x48" href="/favicon-dark-48x48.png" media="(prefers-color-scheme: dark)">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-dark-32x32.png" media="(prefers-color-scheme: dark)">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-dark-16x16.png" media="(prefers-color-scheme: dark)">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">

        {{-- iOS Safari Standalone PWA Launch Splash Screens --}}
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1290-2796.png" media="screen and (device-width: 430px) and (device-height: 932px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1179-2556.png" media="screen and (device-width: 393px) and (device-height: 852px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1170-2532.png" media="screen and (device-width: 390px) and (device-height: 844px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1284-2778.png" media="screen and (device-width: 428px) and (device-height: 926px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1125-2436.png" media="screen and (device-width: 375px) and (device-height: 812px) and (-webkit-device-pixel-ratio: 3) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-750-1334.png" media="screen and (device-width: 375px) and (device-height: 667px) and (-webkit-device-pixel-ratio: 2) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-1668-2388.png" media="screen and (device-width: 834px) and (device-height: 1194px) and (-webkit-device-pixel-ratio: 2) and (orientation: portrait)">
        <link rel="apple-touch-startup-image" href="/pwa/splash/apple-splash-2048-2732.png" media="screen and (device-width: 1024px) and (device-height: 1366px) and (-webkit-device-pixel-ratio: 2) and (orientation: portrait)">

        <style>
            #malon-pwa-splash {
                display: none;
                position: fixed;
                inset: 0;
                z-index: 99999;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                background-color: #F9F6F1;
                color: #2E2A26;
                opacity: 1;
                transition: opacity 280ms ease-out, visibility 280ms ease-out;
                pointer-events: all;
            }
            html.dark #malon-pwa-splash {
                background-color: #2E2A26;
                color: #F9F6F1;
            }
            html.malon-pwa-launching,
            html.malon-pwa-launching body {
                overflow: hidden;
            }
            html.malon-pwa-launching #malon-pwa-splash {
                display: flex;
            }
            #malon-pwa-splash.is-hidden {
                opacity: 0;
                visibility: hidden;
                pointer-events: none;
            }
            #malon-pwa-splash .malon-splash-logo-light {
                display: block;
            }
            #malon-pwa-splash .malon-splash-logo-dark {
                display: none;
            }
            html.dark #malon-pwa-splash .malon-splash-logo-light {
                display: none;
            }
            html.dark #malon-pwa-splash .malon-splash-logo-dark {
                display: block;
            }
            #malon-pwa-splash .malon-splash-tagline {
                margin-top: 10px;
                font-family: 'Manrope', ui-sans-serif, system-ui, -apple-system, sans-serif;
                font-size: 13px;
                font-weight: 500;
                letter-spacing: 0.04em;
                color: #5C534A;
            }
            html.dark #malon-pwa-splash .malon-splash-tagline {
                color: #C5B6A6;
            }
            #malon-pwa-splash .malon-splash-bar {
                margin-top: 26px;
                width: 112px;
                height: 3px;
                border-radius: 999px;
                background: rgba(46, 42, 38, 0.14);
                overflow: hidden;
            }
            html.dark #malon-pwa-splash .malon-splash-bar {
                background: rgba(249, 246, 241, 0.18);
            }
            #malon-pwa-splash .malon-splash-bar::after {
                content: '';
                display: block;
                width: 44%;
                height: 100%;
                border-radius: 999px;
                background: #7A8166;
                animation: malonSplashSlide 1s ease-in-out infinite;
            }
            @keyframes malonSplashPop {
                0% { opacity: 0; transform: scale(0.9); }
                100% { opacity: 1; transform: scale(1); }
            }
            @keyframes malonSplashSlide {
                0% { transform: translateX(-100%); }
                100% { transform: translateX(260%); }
            }
            @media (prefers-reduced-motion: reduce) {
                #malon-pwa-splash .malon-splash-icon,
                #malon-pwa-splash .malon-splash-bar::after {
                    animation: none;
                }
            }
        </style>
        <script>
            (function() {
                try {
                    var isStandalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
                    var alreadyShown = sessionStorage.getItem('malon_pwa_splash_seen') === '1';
                    if (isStandalone && !alreadyShown) {
                        document.documentElement.classList.add('malon-pwa-launching');
                        sessionStorage.setItem('malon_pwa_splash_seen', '1');
                        window.__malonSplashStartedAt = Date.now();
                    }
                } catch (e) {}
            })();
        </script>

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @php($seo = $page['props']['seo'] ?? null)
        <x-inertia::head>
            <title data-inertia="">{{ is_array($seo) && isset($seo['title']) ? $seo['title'] : 'MalonStays — Space for Every Story.' }}</title>
            @if (is_array($seo))
                <meta data-inertia="meta-description" name="description" content="{{ $seo['description'] }}">
                <link data-inertia="canonical" rel="canonical" href="{{ $seo['canonical'] }}">
                <meta data-inertia="robots" name="robots" content="{{ app()->isProduction() ? ($seo['robots'] ?? 'index, follow') : 'noindex, nofollow' }}">
                <meta data-inertia="og-site-name" property="og:site_name" content="{{ $seo['ogSiteName'] ?? 'MalonStays' }}">
                <meta data-inertia="og-title" property="og:title" content="{{ $seo['title'] }}">
                <meta data-inertia="og-description" property="og:description" content="{{ $seo['description'] }}">
                <meta data-inertia="og-type" property="og:type" content="{{ $seo['ogType'] }}">
                <meta data-inertia="og-url" property="og:url" content="{{ $seo['canonical'] }}">
                <meta data-inertia="og-image" property="og:image" content="{{ $seo['ogImage'] }}">
                <meta data-inertia="twitter-card" name="twitter:card" content="summary_large_image">
                <meta data-inertia="twitter-title" name="twitter:title" content="{{ $seo['title'] }}">
                <meta data-inertia="twitter-description" name="twitter:description" content="{{ $seo['description'] }}">
                <meta data-inertia="twitter-image" name="twitter:image" content="{{ $seo['ogImage'] }}">
                @if (! empty($seo['googleSiteVerification']))
                    <meta data-inertia="google-site-verification" name="google-site-verification" content="{{ $seo['googleSiteVerification'] }}">
                @endif
                @if (! empty($seo['bingSiteVerification']))
                    <meta data-inertia="bing-site-verification" name="msvalidate.01" content="{{ $seo['bingSiteVerification'] }}">
                @endif
                @if (isset($seo['structuredData']))
                    <script data-inertia="structured-data" type="application/ld+json">{!! json_encode($seo['structuredData'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
                @endif
            @endif
        </x-inertia::head>
    </head>
    <body class="bg-background font-sans text-foreground antialiased">
        <div id="malon-pwa-splash" role="status" aria-label="Loading MalonStays">
            <img
                src="/brand/malon/logos/logo-primary.png"
                alt="MalonStays — Space for Every Story."
                width="260"
                height="45"
                className="malon-splash-logo malon-splash-logo-light"
                style="width:min(72vw,260px);height:auto;object-fit:contain;"
            />
            <img
                src="/brand/malon/logos/logo-dark.png"
                alt="MalonStays"
                width="240"
                height="38"
                className="malon-splash-logo malon-splash-logo-dark"
                style="width:min(68vw,240px);height:auto;object-fit:contain;"
            />
            <div class="malon-splash-tagline malon-splash-logo-dark">Space for Every Story.</div>
            <div class="malon-splash-bar" aria-hidden="true"></div>
        </div>
        <script>
            (function() {
                if (!document.documentElement.classList.contains('malon-pwa-launching')) {
                    return;
                }
                var dismissed = false;
                function hideSplash() {
                    if (dismissed) return;
                    dismissed = true;
                    var el = document.getElementById('malon-pwa-splash');
                    var elapsed = Date.now() - (window.__malonSplashStartedAt || Date.now());
                    var remaining = Math.max(0, 420 - elapsed);
                    window.setTimeout(function() {
                        if (el) {
                            el.classList.add('is-hidden');
                            window.setTimeout(function() {
                                if (el && el.parentNode) el.parentNode.removeChild(el);
                                document.documentElement.classList.remove('malon-pwa-launching');
                            }, 300);
                        } else {
                            document.documentElement.classList.remove('malon-pwa-launching');
                        }
                    }, remaining);
                }
                window.addEventListener('malon:app-ready', hideSplash, { once: true });
                window.addEventListener('load', hideSplash, { once: true });
                window.setTimeout(hideSplash, 1800);
            })();
        </script>
        <x-inertia::app />
    </body>
</html>
