<?php

namespace App\Support;

/**
 * فهرست یکتای خطاهای API — تنها منبع حقیقت برای:
 *  ۱) پاسخ JSON به اپ (کد ماشین‌خوان + متن آماده‌ی نمایش به دو زبان)
 *  ۲) اینکه تقصیر کلاینت است (یک خط لاگ، بدون استک) یا تقصیر ما (هشدار ادمین)
 * هیچ کنترلری متن خطا را دستی نمی‌نویسد؛ متن فنیِ استثنا فقط به لاگ می‌رود.
 *
 * اپ باید بر اساس `error` تصمیم بگیرد نه HTTP status: needs_reattest یعنی
 * «دوباره ثبت‌نام کن»، device_disabled یعنی «تلاش نکن»، stale_timestamp یعنی
 * «ساعت را درست کن».
 */
final class ApiError
{
    public const SERVER = 'server_error';

    /** code => [status, level, clientFault, fa, en] */
    private const MAP = [
        // ---------------- تقصیر کلاینت / مسیر منفیِ عادی (بدون هشدار) ----------------
        'bad_request'        => [400, 'info', true, 'درخواست نامعتبر بود. اپ را به آخرین نسخه به‌روز کن.', 'The request was malformed. Please update the app.'],
        'bad_ephemeral_key'  => [400, 'info', true, 'درخواست نامعتبر بود. اپ را به آخرین نسخه به‌روز کن.', 'The request was malformed. Please update the app.'],
        'validation_failed'  => [422, 'info', true, 'اطلاعات ارسالی کامل یا درست نیست.', 'Some required information is missing or invalid.'],
        'stale_timestamp'    => [401, 'info', true, 'ساعت گوشی با سرور هماهنگ نیست. «تاریخ و ساعت خودکار» را روشن کن.', 'Your phone clock is out of sync. Turn on automatic date & time.'],
        'needs_reattest'     => [401, 'info', true, 'اعتبار این دستگاه تمام شده؛ اپ را دوباره باز کن تا خودکار ثبت شود.', 'This device needs to register again. Reopen the app.'],
        'unknown_device'     => [401, 'info', true, 'این دستگاه شناخته نشد؛ اپ را دوباره باز کن.', 'This device is not recognised. Please reopen the app.'],
        'replay'             => [409, 'info', true, 'درخواست تکراری بود. چند لحظه بعد دوباره تلاش کن.', 'Duplicate request. Please try again in a moment.'],
        'bad_signature'      => [403, 'warning', true, 'اعتبارسنجی درخواست ناموفق بود. اپ را ببند و دوباره باز کن.', "We couldn't verify this request. Please reopen the app."],
        'bad_device_key'     => [403, 'warning', true, 'شناسه‌ی این نصب معتبر نیست. اپ را حذف و دوباره نصب کن.', 'This installation is no longer valid. Please reinstall the app.'],
        'bad_challenge'      => [403, 'info', true, 'مهلت ثبت‌نام تمام شد. دوباره تلاش کن.', 'Registration timed out. Please try again.'],
        'attestation_failed' => [403, 'warning', true, 'این نسخه از اپ تأیید نشد. نسخه‌ی رسمی را نصب کن.', 'This build could not be verified. Please install the official version.'],
        'device_disabled'    => [403, 'info', true, 'دسترسی این دستگاه غیرفعال شده است.', 'Access for this device has been disabled.'],
        'rate_limited'       => [429, 'info', true, 'تعداد درخواست‌ها زیاد شد. کمی صبر کن و دوباره امتحان کن.', 'Too many requests. Please wait and try again.'],
        'not_found'          => [404, 'info', true, 'این درخواست روی سرور پشتیبانی نمی‌شود. اپ را به‌روز کن.', 'This request is not supported. Please update the app.'],
        'method_not_allowed' => [405, 'info', true, 'این درخواست روی سرور پشتیبانی نمی‌شود. اپ را به‌روز کن.', 'This request is not supported. Please update the app.'],
        'payload_too_large'  => [413, 'info', true, 'حجم اطلاعات ارسالی زیاد است.', 'The payload is too large.'],
        'quota_exhausted'    => [403, 'info', true, 'حجم اشتراکت تمام شده. با دیدن یک تبلیغ حجم رایگان بگیر.', 'Your data allowance is used up. Watch an ad to get more.'],
        'subscription_inactive' => [403, 'info', true, 'اشتراک این دستگاه فعال نیست.', "This device's subscription is not active."],
        'maintenance'        => [503, 'info', true, 'سرویس در حال به‌روزرسانی است. کمی بعد سر بزن.', 'We are under maintenance. Please check back shortly.'],

        // ---------------- تقصیر ما (هشدار به ادمین) ----------------
        'no_servers'         => [503, 'critical', false, 'فعلاً سروری برای اتصال نیست. کمی بعد دوباره تلاش کن.', 'No servers are available right now. Please try again shortly.'],
        'no_key'             => [503, 'critical', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'key_corrupt'        => [503, 'critical', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'storage_failure'    => [503, 'critical', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'misconfigured'      => [503, 'critical', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'panel_unavailable'  => [503, 'error', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'panel_rejected'     => [502, 'critical', false, 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کن.', 'Service is temporarily unavailable. Please try again shortly.'],
        'attestation_unavailable' => [503, 'error', false, 'ثبت دستگاه موقتاً ممکن نیست. کمی بعد دوباره تلاش کن.', 'Device registration is temporarily unavailable. Please try again shortly.'],
        self::SERVER         => [500, 'error', false, 'مشکلی در سرور پیش آمد و به تیم خبر داده شد. کمی بعد دوباره تلاش کن.', 'Something went wrong on our side. Our team has been notified.'],
    ];

    public static function known(string $code): bool
    {
        return isset(self::MAP[$code]);
    }

    public static function status(string $code): int
    {
        return self::MAP[$code][0] ?? 500;
    }

    /** سطح PSR برای لاگ. */
    public static function level(string $code): string
    {
        return self::MAP[$code][1] ?? 'error';
    }

    /** true = مسیر منفیِ عادی (یک خط لاگ، بدون استک، بدون هشدار جداگانه). */
    public static function isClientFault(string $code): bool
    {
        return self::MAP[$code][2] ?? false;
    }

    public static function fa(string $code): string
    {
        return self::MAP[$code][3] ?? self::MAP[self::SERVER][3];
    }

    public static function en(string $code): string
    {
        return self::MAP[$code][4] ?? self::MAP[self::SERVER][4];
    }

    /**
     * بدنه‌ی استاندارد پاسخ خطا. متن فنیِ داخلی عمداً اینجا نیست — حتی با
     * APP_DEBUG — و فقط با ref در لاگ پیدا می‌شود.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function payload(string $code, ?string $ref = null, array $extra = []): array
    {
        return array_filter([
            'error'      => $code,
            'message'    => self::en($code),
            'message_fa' => self::fa($code),
            'ref'        => $ref,
        ], fn ($v) => $v !== null) + $extra;
    }
}
