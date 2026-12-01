<?php

return [

    /*
    |--------------------------------------------------------------------------
    | NOX-DEFENSE — config-API security
    |--------------------------------------------------------------------------
    | لایه‌ی L2 (پاکت double-DH) کاملاً اینجا پیاده شده و مستقل از TLS است.
    | جزئیات کامل: docs/SECURITY.md
    */

    // زمینه‌ی KDF — باید دقیقاً با سمت کلاینت (Dart) یکی باشد.
    'kdf_context' => 'noxvpn/v1/kdf',

    // نسخه‌ی پروتکل پاکت (بایت اول envelope و AAD).
    'envelope_version' => 0x01,

    'request' => [
        // حداکثر اختلاف مجاز ساعت کلاینت/سرور (ثانیه) برای جلوگیری از replay قدیمی.
        'timestamp_skew' => 60,
        // مدت نگه‌داری nonce برای رد درخواست تکراری (ثانیه).
        'nonce_ttl' => 120,
        // آیا امضای ECDSA هر درخواست الزامی است؟ (بعد از فعال‌سازی enrollment: true)
        'require_signature' => (bool) env('VPN_REQUIRE_SIGNATURE', false),
        // محدودیت نرخ per-device
        'rate_per_minute' => (int) env('VPN_RATE_PER_MINUTE', 6),
        'rate_per_day' => (int) env('VPN_RATE_PER_DAY', 200),
    ],

    'configs' => [
        // طول عمر پاسخ (ثانیه) — اپ بعد از این باید دوباره بگیرد.
        'ttl' => (int) env('VPN_CONFIG_TTL', 600),
        // اندازه‌ی زیرمجموعه‌ی per-device. 0 = همه‌ی سرورهای فعال (UX کامل).
        // مقدار >0 آسیب نشت را محدود می‌کند اما تعداد گزینه‌های کاربر را کم می‌کند.
        'subset_size' => (int) env('VPN_SUBSET_SIZE', 0),
    ],

    'attestation' => [
        // null  = پذیرش برای توسعه (بدون Google) — فقط محیط dev
        // google = بررسی واقعی Play Integrity (نیازمند سرویس‌اکانت Google)
        'driver' => env('VPN_ATTESTATION_DRIVER', 'null'),
        'android_package' => env('VPN_ANDROID_PACKAGE', 'com.parsashonam.vpn'),
        // اعتبار enrollment چند روز است (پس از آن نیاز به re-attest).
        'device_ttl_days' => (int) env('VPN_DEVICE_TTL_DAYS', 30),
        // برای درایور google:
        'google_credentials' => env('VPN_GOOGLE_CREDENTIALS'), // مسیر json سرویس‌اکانت
        'expected_cert_sha256' => array_filter(explode(',', (string) env('VPN_APK_CERT_SHA256', ''))),
    ],
];
