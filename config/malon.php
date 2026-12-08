<?php

declare(strict_types=1);

return [
    'owner_verification' => [
        'disk' => env('MALON_OWNER_VERIFICATION_DISK', 'owner_verification'),
        'max_document_kb' => (int) env('MALON_OWNER_MAX_DOCUMENT_KB', 10240),
        'declaration_version' => '2026.1',
        'allowed_mime_types' => [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ],
    ],

    'property_management' => [
        'max_properties_per_owner' => (int) env('MALON_MAX_PROPERTIES_PER_OWNER', 0),
    ],

    'property_media' => [
        'private_disk' => env('MALON_PROPERTY_MEDIA_PRIVATE_DISK', 'property_media_private'),
        'public_disk' => env('MALON_PROPERTY_MEDIA_PUBLIC_DISK', 'property_media_public'),
        'max_image_kb' => (int) env('MALON_PROPERTY_MAX_IMAGE_KB', 8192),
        'max_images_per_property' => (int) env('MALON_PROPERTY_MAX_IMAGES', 50),
        'min_width' => (int) env('MALON_PROPERTY_MIN_IMAGE_WIDTH', 100),
        'min_height' => (int) env('MALON_PROPERTY_MIN_IMAGE_HEIGHT', 100),
        'max_width' => (int) env('MALON_PROPERTY_MAX_IMAGE_WIDTH', 8000),
        'max_height' => (int) env('MALON_PROPERTY_MAX_IMAGE_HEIGHT', 8000),
        'optimized_max_width' => 1600,
        'thumbnail_width' => 480,
        'webp_quality' => 82,
        'jpeg_quality' => 84,
        'min_property_photos' => (int) env('MALON_PROPERTY_MIN_PHOTOS', 3),
        'min_room_photos_per_type' => (int) env('MALON_PROPERTY_MIN_ROOM_PHOTOS_PER_TYPE', 1),
        'allowed_mime_types' => [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ],
    ],

    'property_verification' => [
        'disk' => env('MALON_PROPERTY_VERIFICATION_DISK', 'property_verification'),
        'max_document_kb' => (int) env('MALON_PROPERTY_MAX_DOCUMENT_KB', 10240),
        'declaration_version' => '2026.1',
        'allowed_mime_types' => [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ],
    ],

    'amenity_management' => [
        'declaration_version' => '2026.1',
    ],

    'pricing' => [
        'currency_code' => env('MALON_PRICING_CURRENCY', 'INR'),
        'currency_minor_unit' => (int) env('MALON_PRICING_CURRENCY_MINOR_UNIT', 2),
        'timezone' => env('MALON_PRICING_TIMEZONE', 'Asia/Kolkata'),
        'durations' => [
            'daily' => [
                'days' => (int) env('MALON_PRICING_DAILY_DAYS', 1),
                'label' => 'Daily',
            ],
            'weekly' => [
                'days' => (int) env('MALON_PRICING_WEEKLY_DAYS', 7),
                'label' => 'Weekly',
            ],
            'monthly' => [
                'days' => (int) env('MALON_PRICING_MONTHLY_DAYS', 30),
                'label' => 'Monthly',
            ],
        ],
        'check_in_time' => env('MALON_STANDARD_CHECK_IN_TIME', '09:00'),
        'check_out_time' => env('MALON_STANDARD_CHECK_OUT_TIME', '08:00'),
        'earliest_early_check_in_time' => env('MALON_EARLIEST_EARLY_CHECK_IN_TIME', '07:00'),
        'min_rate_amount_minor' => env('MALON_MIN_RATE_AMOUNT_MINOR') !== null
            ? (int) env('MALON_MIN_RATE_AMOUNT_MINOR')
            : null,
        'max_rate_amount_minor' => env('MALON_MAX_RATE_AMOUNT_MINOR') !== null
            ? (int) env('MALON_MAX_RATE_AMOUNT_MINOR')
            : null,
    ],

    'fulfillment' => [
        'no_show_grace_hours' => max(0, (int) env('MALON_NO_SHOW_GRACE_HOURS', 0)),
    ],

    'payments' => [
        'gateway' => env('MALON_PAYMENT_GATEWAY', 'cashfree'),
        'live_enabled' => (bool) env('MALON_PAYMENTS_LIVE_ENABLED', (bool) env('CASHFREE_LIVE_ENABLED', false)),
        'checkout_expiry_minutes' => (int) env('MALON_CHECKOUT_EXPIRY_MINUTES', 15),
        'currency_code' => 'INR',
        // Legacy read-only compatibility block — Razorpay is disabled for all new MalonStays payments.
        'razorpay' => [
            'key_id' => env('RAZORPAY_KEY_ID', ''),
            'key_secret' => env('RAZORPAY_KEY_SECRET', ''),
            'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET', ''),
            'mode' => env('RAZORPAY_MODE', 'decommissioned'),
        ],
    ],

    'customer_protection' => [
        'grievance_officer' => [
            'name' => env('MALON_GRIEVANCE_OFFICER_NAME', 'MalonStays Grievance Redressal Cell'),
            'designation' => env('MALON_GRIEVANCE_OFFICER_DESIGNATION', 'Grievance Officer'),
            'email' => env('MALON_GRIEVANCE_OFFICER_EMAIL', 'grievance@malonstays.com'),
            'phone' => env('MALON_GRIEVANCE_OFFICER_PHONE', ''),
            'address' => env('MALON_GRIEVANCE_OFFICER_ADDRESS', 'Registered office address pending owner confirmation (India)'),
        ],
        'sla' => [
            'acknowledgement_hours' => 48,
            'resolution_days' => 30,
        ],
        'relocation' => [
            'default_offer_validity_hours' => 24,
        ],
        'attachments' => [
            'disk' => 'local',
            'max_kb' => 5120,
            'allowed_mime_types' => [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf',
            ],
        ],
    ],

    'settlements' => [
        'enabled' => (bool) env('MALON_PARTNER_SETTLEMENTS_ENABLED', false),
        'route_enabled' => (bool) env('MALON_LEGACY_ROUTE_ENABLED', false),
        'route_subsidy_source_account' => env('MALON_LEGACY_ROUTE_SUBSIDY_SOURCE_ACCOUNT'),
        'hold_interval_hours' => (int) env('MALON_SETTLEMENT_HOLD_HOURS', 24),
        'default_commission_rate_bps' => env('MALON_DEFAULT_COMMISSION_BPS') !== null
            ? (int) env('MALON_DEFAULT_COMMISSION_BPS')
            : null,
        'platform_gstin' => env('MALON_PLATFORM_GSTIN', 'PENDING-OWNER-APPROVAL'),
        'platform_legal_name' => env('MALON_PLATFORM_LEGAL_NAME', 'MalonStays (Legal Entity Pending Owner Approval)'),
        'platform_sac_code' => '998552',
        'commission_gst_rate_bps' => 1800, // 18.00% GST on marketplace commission
        'default_tds_rate_bps' => 10, // 0.10% withholding under Income-tax Act, 2025 Section 393(1) Table Sl. No. 8(v) (formerly 194-O)
        'tds_individual_huf_threshold_minor' => 50000000, // INR 5,00,000 threshold in paise
    ],

    'reviews' => [
        'submission_window_days' => (int) env('MALON_REVIEW_SUBMISSION_WINDOW_DAYS', 30),
        'edit_window_days' => (int) env('MALON_REVIEW_EDIT_WINDOW_DAYS', 7),
        'max_content_length' => (int) env('MALON_REVIEW_MAX_CONTENT_LENGTH', 3000),
        'category_ratings_enabled' => (bool) env('MALON_REVIEW_CATEGORY_RATINGS_ENABLED', true),
        'moderation_required' => (bool) env('MALON_REVIEW_MODERATION_REQUIRED', true),
    ],

    'otp' => [
        'provider' => env('MALON_OTP_PROVIDER', 'disabled'),
        'enabled' => (bool) env('MALON_OTP_ENABLED', false),
        'customer_verification_enabled' => (bool) env('MALON_OTP_CUSTOMER_VERIFICATION_ENABLED', false),
        'customer_login_enabled' => (bool) env('MALON_OTP_CUSTOMER_LOGIN_ENABLED', false),
        'customer_registration_enabled' => (bool) env('MALON_OTP_CUSTOMER_REGISTRATION_ENABLED', false),
        'partner_verification_enabled' => (bool) env('MALON_OTP_PARTNER_VERIFICATION_ENABLED', false),
        'partner_registration_enabled' => (bool) env('MALON_OTP_PARTNER_REGISTRATION_ENABLED', false),
        'secret' => env('MALON_OTP_SECRET', ''),
        'ttl_minutes' => (int) env('MALON_OTP_TTL_MINUTES', 5),
        'resend_cooldown_seconds' => (int) env('MALON_OTP_RESEND_COOLDOWN_SECONDS', 60),
        'max_sends_per_hour' => (int) env('MALON_OTP_MAX_SENDS_PER_HOUR', 5),
        'max_sends_per_day' => (int) env('MALON_OTP_MAX_SENDS_PER_DAY', 10),
        'max_daily_global_sends' => (int) env('MALON_OTP_MAX_DAILY_GLOBAL_SENDS', 1000),
        'max_attempts' => (int) env('MALON_OTP_MAX_ATTEMPTS', 5),
        'test_mode' => (bool) env('MALON_OTP_TEST_MODE', false),
    ],
    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID', ''),
        'auth_token' => env('TWILIO_AUTH_TOKEN', ''),
        'verification_ttl_seconds' => (int) env('TWILIO_VERIFY_TTL_SECONDS', 600),
        'verify_service_sid' => env('TWILIO_VERIFY_SERVICE_SID', ''),
    ],

    'notifications' => [
        'enabled' => (bool) env('MALON_NOTIFICATIONS_ENABLED', true),
        'channels' => [
            'in_app' => [
                'enabled' => (bool) env('MALON_DATABASE_NOTIFICATIONS_ENABLED', true),
            ],
            'email' => [
                'enabled' => (bool) env('MALON_EMAIL_ENABLED', true),
                'from_address' => env('MAIL_FROM_ADDRESS', 'no-reply@malonstays.com'),
                'from_name' => env('MAIL_FROM_NAME', 'MalonStays'),
                'support_email' => env('MALON_SUPPORT_EMAIL', 'support@malonstays.com'),
                'mailboxes' => [
                    'default' => env('MAIL_FROM_ADDRESS', 'no-reply@malonstays.com'),
                    'bookings' => env('MALON_BOOKINGS_EMAIL', 'bookings@malonstays.com'),
                    'support' => env('MALON_SUPPORT_EMAIL', 'support@malonstays.com'),
                    'grievance' => env('MALON_GRIEVANCE_EMAIL', 'grievance@malonstays.com'),
                    'admin' => env('MALON_ADMIN_EMAIL', 'admin@malonstays.com'),
                    'notifications' => env('MALON_NOTIFICATIONS_EMAIL', 'notifications@malonstays.com'),
                    'sales' => env('MALON_SALES_EMAIL', 'sales@malonstays.com'),
                    'info' => env('MALON_INFO_EMAIL', 'info@malonstays.com'),
                ],
            ],
            'sms' => [
                'enabled' => (bool) env('MALON_SMS_ENABLED', false),
                'provider' => env('MALON_SMS_PROVIDER', 'msg91'),
                'auth_key' => env('MALON_SMS_AUTH_KEY', ''),
                'sender_id' => env('MALON_SMS_SENDER_ID', 'MALONS'),
                'otp_template_id' => env('MALON_SMS_OTP_TEMPLATE_ID', ''),
                'dlt_pe_id' => env('MALON_SMS_DLT_PE_ID', ''),
                'webhook_secret' => env('MALON_SMS_WEBHOOK_SECRET', ''),
                'mode' => env('MALON_SMS_MODE', 'test'),
            ],
            'whatsapp' => [
                'enabled' => (bool) env('MALON_WHATSAPP_ENABLED', false),
                'provider' => 'meta_cloud_api',
                'phone_number_id' => env('MALON_WHATSAPP_PHONE_NUMBER_ID', ''),
                'waba_id' => env('MALON_WHATSAPP_WABA_ID', ''),
                'access_token' => env('MALON_WHATSAPP_ACCESS_TOKEN', ''),
                'webhook_verify_token' => env('MALON_WHATSAPP_WEBHOOK_VERIFY_TOKEN', ''),
                'app_secret' => env('MALON_WHATSAPP_APP_SECRET', ''),
                'graph_version' => env('MALON_WHATSAPP_GRAPH_VERSION', 'v21.0'),
                'mode' => env('MALON_WHATSAPP_MODE', 'test'),
            ],
            'push' => [
                'enabled' => (bool) env('MALON_PUSH_NOTIFICATIONS_ENABLED', true),
                'provider' => 'expo',
                'endpoint' => env('EXPO_PUSH_ENDPOINT', 'https://exp.host/--/api/v2/push/send'),
                'receipts_endpoint' => env('EXPO_RECEIPTS_ENDPOINT', 'https://exp.host/--/api/v2/push/getReceipts'),
                'expo_token' => env('EXPO_ACCESS_TOKEN', ''),
            ],
            'web_push' => [
                'enabled' => (bool) env('MALON_WEB_PUSH_ENABLED', true),
                'vapid_public_key' => env('VAPID_PUBLIC_KEY', ''),
                'vapid_private_key' => env('VAPID_PRIVATE_KEY', ''),
                'vapid_subject' => env('VAPID_SUBJECT', 'mailto:notifications@malonstays.com'),
                'ttl' => (int) env('MALON_WEB_PUSH_TTL', 2419200),
            ],
        ],
        'retention_days' => (int) env('MALON_NOTIFICATION_RETENTION_DAYS', 90),
        'max_retry_attempts' => (int) env('MALON_NOTIFICATION_MAX_RETRIES', 3),
        'queue' => env('MALON_NOTIFICATION_QUEUE', 'notifications'),
        'high_priority_queue' => env('MALON_NOTIFICATION_HIGH_PRIORITY_QUEUE', 'notifications_high'),
    ],

    'contact' => [
        'phone' => env('MALON_CONTACT_PHONE', ''),
        'whatsapp' => env('MALON_WHATSAPP_NUMBER', ''),
        'whatsapp_raw' => env('MALON_WHATSAPP_RAW', ''),
        'email' => env('MALON_SUPPORT_EMAIL', 'support@malonstays.com'),
        'partners_email' => env('MALON_PARTNERS_EMAIL', 'partners@malonstays.com'),
        'hours' => 'Monday – Saturday: 9:00 AM – 8:00 PM IST',
        'address' => env('MALON_OFFICE_ADDRESS', 'Registered office address pending owner confirmation (India)'),
    ],

    'customer_kyc' => [
        'enabled' => (bool) env('CUSTOMER_KYC_ENABLED', false),
        'required_for_booking' => (bool) env('CUSTOMER_KYC_REQUIRED_FOR_BOOKING', false),
        'provider' => env('CUSTOMER_KYC_PROVIDER', 'disabled'),
        'test_mode' => (bool) env('CUSTOMER_KYC_TEST_MODE', false),
        'session_ttl_minutes' => max(5, (int) env('CUSTOMER_KYC_SESSION_TTL_MINUTES', 15)),
        'verification_validity_days' => max(30, (int) env('CUSTOMER_KYC_VALIDITY_DAYS', 365)),
        'retention_days' => max(30, (int) env('CUSTOMER_KYC_RETENTION_DAYS', 365)),
        'max_attempts_per_day' => max(1, (int) env('CUSTOMER_KYC_MAX_ATTEMPTS_PER_DAY', 5)),
        'consent_version' => '2026.1',
        'privacy_notice_version' => '2026.1',
        'hmac_key' => env('CUSTOMER_KYC_HMAC_KEY', ''),
        'hmac_previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('CUSTOMER_KYC_HMAC_PREVIOUS_KEYS', ''))))),
        'callback_url' => env('CUSTOMER_KYC_CALLBACK_URL', ''),
        'manual_review_enabled' => (bool) env('CUSTOMER_KYC_MANUAL_REVIEW_ENABLED', true),
        'legacy_reservation_grace_enabled' => (bool) env('CUSTOMER_KYC_LEGACY_GRACE_ENABLED', true),
        'enforcement_effective_at' => env('CUSTOMER_KYC_ENFORCEMENT_EFFECTIVE_AT'),
        'providers' => [
            'decentro' => [
                'base_url' => env('CUSTOMER_KYC_PROVIDER_BASE_URL', ''),
                'client_id' => env('CUSTOMER_KYC_CLIENT_ID', ''),
                'client_secret' => env('CUSTOMER_KYC_CLIENT_SECRET', ''),
                'module_secret' => env('CUSTOMER_KYC_MODULE_SECRET', ''),
                'webhook_secret' => env('CUSTOMER_KYC_WEBHOOK_SECRET', ''),
                'webhook_signature_header' => env('CUSTOMER_KYC_WEBHOOK_SIGNATURE_HEADER', 'X-Signature'),
                'webhook_signature_encoding' => env('CUSTOMER_KYC_WEBHOOK_SIGNATURE_ENCODING', 'base64'),
                'timeout_seconds' => 15,
                'supported_documents' => ['aadhaar', 'driving_licence'],
                'uistream_map' => [
                    'aadhaar' => 'DIGILOCKER_AADHAAR',
                    'driving_licence' => 'DIGILOCKER',
                ],
            ],
        ],
    ],

    'social' => [
        'facebook' => [
            'username' => 'malonstays',
            'url' => 'https://facebook.com/malonstays',
        ],
        'instagram' => [
            'username' => 'malonstays',
            'url' => 'https://instagram.com/malonstays',
        ],
        'whatsapp' => [
            'number' => env('MALON_WHATSAPP_NUMBER', ''),
            'url' => env('MALON_WHATSAPP_RAW', '') !== '' ? 'https://wa.me/'.env('MALON_WHATSAPP_RAW') : '',
        ],
    ],

    'app_links' => [
        'android_package' => env('MALON_ANDROID_PACKAGE', 'com.malonstays.app.dev'),
        'android_sha256_fingerprints' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MALON_ANDROID_SHA256_FINGERPRINTS', ''))
        ))),
        'apple_app_id' => env('MALON_APPLE_APP_ID', ''),
    ],
];
