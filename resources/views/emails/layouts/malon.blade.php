<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subject ?? 'MalonStays Notification' }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #F9F6F1;
            font-family: 'Manrope', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            color: #2E2A26;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            padding: 32px 16px;
        }
        .header {
            text-align: center;
            padding-bottom: 24px;
        }
        .logo-text {
            font-family: 'Manrope', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 30px;
            font-weight: 800;
            letter-spacing: -0.03em;
            color: #2E2A26;
            text-decoration: none;
            line-height: 1.1;
            text-transform: lowercase;
        }
        .logo-accent {
            color: #7A8166;
        }
        .badge {
            display: inline-block;
            font-family: 'Poppins', 'Manrope', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.4px;
            background-color: #E6D8C9;
            color: #2E2A26;
            padding: 4px 14px;
            border-radius: 9999px;
            margin-top: 10px;
            border: 1px solid #C5B6A6;
        }
        .card {
            background-color: #FFFFFF;
            border-radius: 16px;
            border: 1px solid #E6D8C9;
            padding: 32px;
            box-shadow: 0 4px 14px rgba(46, 42, 38, 0.05);
        }
        .title {
            font-family: 'Poppins', 'Manrope', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 20px;
            font-weight: 700;
            color: #2E2A26;
            margin-top: 0;
            margin-bottom: 16px;
            line-height: 1.35;
        }
        .content {
            font-size: 15px;
            line-height: 1.65;
            color: #2E2A26;
            margin-bottom: 24px;
        }
        .details-box {
            background-color: #F9F6F1;
            border-left: 4px solid #7A8166;
            padding: 16px 20px;
            border-radius: 0 12px 12px 0;
            margin: 20px 0;
            font-size: 14px;
        }
        .details-box table {
            width: 100%;
            border-collapse: collapse;
        }
        .details-box td {
            padding: 5px 0;
            vertical-align: top;
        }
        .details-label {
            font-family: 'Manrope', -apple-system, BlinkMacSystemFont, sans-serif;
            color: #5C534A;
            width: 42%;
            font-weight: 600;
            font-size: 13px;
        }
        .details-value {
            color: #2E2A26;
            font-weight: 700;
            text-align: right;
            font-size: 14px;
        }
        .btn-wrapper {
            text-align: center;
            margin: 28px 0 12px 0;
        }
        .btn {
            display: inline-block;
            background-color: #2E2A26;
            color: #F9F6F1 !important;
            font-family: 'Manrope', -apple-system, BlinkMacSystemFont, sans-serif;
            font-weight: 700;
            font-size: 15px;
            padding: 12px 30px;
            border-radius: 9999px;
            text-decoration: none;
            letter-spacing: 0.3px;
            box-shadow: 0 4px 10px rgba(46, 42, 38, 0.16);
        }
        .footer {
            text-align: center;
            padding-top: 24px;
            font-size: 12px;
            line-height: 1.6;
            color: #5C534A;
        }
        .footer a {
            color: #2E2A26;
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <a href="{{ config('app.url', 'https://malonstays.com') }}" style="display: inline-block; text-decoration: none;">
                <img
                    src="{{ url(\App\Models\PlatformSetting::get('brand.email_header_logo_url', '/brand/malon/logos/logo-light.png') ?: '/brand/malon/logos/logo-light.png') }}"
                    alt="MalonStays"
                    width="200"
                    height="31"
                    style="display: block; margin: 0 auto; width: 200px; max-width: 100%; height: auto; border: 0;"
                >
            </a>
            <div>
                <span class="badge">Space for Every Story.</span>
            </div>
        </div>

        <div class="card">
            @yield('content')
        </div>

        <div class="footer">
            <p>
                <strong>MalonStays</strong><br>
                {{ config('malon.contact.address', 'India') }}
            </p>
            <p>
                Grievance Redressal Cell: <a href="mailto:{{ config('malon.customer_protection.grievance_officer.email', 'grievance@malonstays.com') }}">{{ config('malon.customer_protection.grievance_officer.email', 'grievance@malonstays.com') }}</a> |
                Support: <a href="mailto:{{ config('malon.contact.email', 'support@malonstays.com') }}">{{ config('malon.contact.email', 'support@malonstays.com') }}</a>
            </p>
            @if(!empty($unsubscribeUrl))
                <p style="margin-top: 8px;">
                    <a href="{{ $unsubscribeUrl }}" style="color: #5C534A; text-decoration: underline; font-size: 11px;">
                        Manage Notification Preferences / Unsubscribe
                    </a>
                </p>
            @endif
            <p style="color: #5C534A; font-size: 11px;">
                This is an automated notification regarding your verified booking, account activity, or operations on MalonStays.
            </p>
        </div>
    </div>
</body>
</html>
