<?php

namespace App\Services\Telegram;

use Illuminate\Support\Carbon;

/**
 * تبدیل داده‌ی خام به متنی که می‌شود بی‌خطر به تلگرام فرستاد.
 *
 * چرا parse_mode=HTML و نه MarkdownV2؟ در MarkdownV2 باید هجده کاراکتر را
 * اسکیپ کرد و متن فارسیِ هشدارها پر از «.» و «-» است؛ یک مورد جاافتاده یعنی
 * «can't parse entities» و گم شدن کل هشدار — دقیقاً وقتی که لازمش داریم.
 * در HTML فقط & و < و > مهم‌اند و اسکیپ‌شان تضمین‌شده است.
 */
final class TelegramFormatter
{
    /** تنها راه مجاز گذاشتن متنِ غیرقابل‌اعتماد داخل پیام. */
    public static function esc(?string $text): string
    {
        // ENT_NOQUOTES: تلگرام &#039; را نمی‌شناسد و کوتیشن خام بی‌خطر است
        return htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** هر چیزی که نباید از سرور بیرون برود. همیشه قبل از esc(). */
    public static function redact(?string $text): string
    {
        $text = (string) $text;

        foreach (TelegramSettings::load()->secrets as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }
        foreach ((array) config('telegram.redact', []) as $pattern) {
            $text = (string) (preg_replace($pattern, '[redacted]', $text) ?? $text);
        }

        return $text;
    }

    /**
     * برش امن روی متنِ از قبل اسکیپ‌شده: نه وسط کاراکتر فارسی و نه وسط entity
     * مثل &amp; (که تلگرام را با «unsupported start tag» می‌ترکاند).
     */
    public static function clip(string $escaped, int $max): string
    {
        if ($max < 16 || mb_strlen($escaped, 'UTF-8') <= $max) {
            return $escaped;
        }

        $cut = mb_substr($escaped, 0, $max - 1, 'UTF-8');
        $cut = (string) preg_replace('/&[#a-zA-Z0-9]{0,8}$/', '', $cut);

        return rtrim($cut) . '…';
    }

    /** فقط پیشوند شناسه‌ی دستگاه: کل UUID در چت نه لازم است نه امن. */
    public static function deviceRef(?string $deviceId): ?string
    {
        return filled($deviceId) ? mb_substr((string) $deviceId, 0, 8) . '…' : null;
    }

    /** ادمین به وقت تهران فکر می‌کند؛ سرور روی UTC می‌ماند. */
    public static function tehran(?Carbon $at = null): string
    {
        return ($at ?? now())->copy()
            ->timezone((string) config('telegram.timezone', 'Asia/Tehran'))
            ->format('Y-m-d H:i:s');
    }

    public static function emoji(string $level): string
    {
        return match (strtolower($level)) {
            'emergency', 'alert', 'critical' => '🚨',
            'error'                          => '⛔️',
            'warning'                        => '⚠️',
            default                          => 'ℹ️',
        };
    }
}
