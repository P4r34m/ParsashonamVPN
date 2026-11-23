<?php

namespace App\Services\Panel;

use RuntimeException;

/**
 * خطای ارتباط یا منطق پنل.
 *
 * هدف این است که فراخواننده بتواند «کاربر نیست» را از «پنل خراب است» تفکیک کند:
 * اولی یعنی باید کاربر را بسازیم، دومی یعنی باید fail-soft شویم و کانفیگ‌های
 * کش‌شده را تحویل دهیم تا اپ کور نشود.
 */
class PanelException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $notFound = false,
        public readonly bool $unauthorized = false,
        /**
         * آیا ممکن است پنل درخواست را اجرا کرده باشد؟ (تایم‌اوتِ پس از ارسال، یا ۵xx)
         * برای عملیاتِ غیرتکرارپذیر (افزودن حجم) یعنی «پیش از تکرار، اول بخوان».
         */
        public readonly bool $maybeApplied = false,
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self("پنل چنین چیزی ندارد: {$what}", 404, notFound: true);
    }

    public static function unauthorized(string $detail = ''): self
    {
        return new self(trim("دسترسی پنل رد شد. {$detail}"), 401, unauthorized: true);
    }

    public static function http(int $status, string $body): self
    {
        return new self("پاسخ ناموفق پنل ({$status}): " . mb_substr($body, 0, 300), $status, maybeApplied: $status >= 500);
    }

    /**
     * cURL 7/6 (اتصال/DNS) یعنی درخواست اصلاً نرسید؛ بقیه (به‌ویژه 28 = تایم‌اوت)
     * یعنی شاید رسیده و اجرا شده باشد.
     */
    public static function unreachable(string $detail): self
    {
        $notSent = (bool) preg_match('/cURL error (6|7)\b|Could not resolve|Connection refused|Failed to connect/i', $detail);

        return new self('پنل در دسترس نیست: ' . mb_substr($detail, 0, 200), maybeApplied: ! $notSent);
    }

    /** آیا ارزش دارد با کش/داده‌ی قبلی ادامه دهیم؟ */
    public function isTransient(): bool
    {
        return ! $this->notFound && ! $this->unauthorized;
    }
}
