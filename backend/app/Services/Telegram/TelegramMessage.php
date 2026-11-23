<?php

namespace App\Services\Telegram;

/**
 * یک هشدار، همان‌طور که ادمین لازم دارد ببیند: چه شد، چقدر بد، کجا، کدام دستگاه،
 * چرا، کِی، و ref برای پیدا کردن همان درخواست در لاگ. نه بیشتر — هر فیلد اضافه
 * یعنی احتمال نشت.
 */
final class TelegramMessage
{
    /** چند بار دیگر همین خطا از آخرین هشدار تکرار شده. */
    public int $repeats = 0;

    /** @param  array<string, scalar|null>  $extra */
    public function __construct(
        public readonly string $event,
        public readonly string $level = 'error',
        public readonly string $reason = '',
        public readonly ?string $code = null,
        public readonly ?string $endpoint = null,
        public readonly ?string $deviceId = null,
        public readonly ?string $ref = null,
        public readonly array $extra = [],
        public readonly ?string $details = null,
        /** رخدادِ پولیِ per-user (مثلاً پاداشِ نامعلوم): هر دستگاه هشدارِ خودش را می‌گیرد */
        public readonly bool $perDevice = false,
        /**
         * تاپیک مقصد در گروه فورومی (server|app|security|ads؛ ناشناخته = server).
         * در اثر انگشت نیست: رویداد/کدِ دو دسته هیچ‌وقت یکی نیست.
         */
        public readonly string $category = TelegramTopics::DEFAULT,
    ) {
    }

    /**
     * دو رخداد وقتی «یکی»اند که رویداد/سطح/کد/مسیر و متنِ نرمال‌شده‌شان یکی باشد.
     * عدد و هش از متن حذف می‌شود، وگرنه هر تکرار اثر انگشت تازه می‌ساخت.
     */
    public function fingerprint(): string
    {
        // آدرس‌ها کامل حذف می‌شوند (پیامِ خطای Guzzle «for <url>» دارد و مسیرِ هر دستگاه
        // فرق می‌کند) و هشِ hex بدون \b: بعد از «fv_» مرزِ کلمه نیست. وگرنه یک قطعیِ پنل
        // به‌ازای هر دستگاه یک هشدار می‌ساخت و بودجه‌ی دقیقه‌ای را برای بقیه تمام می‌کرد.
        $normalized = (string) preg_replace(
            ['~https?://\S+~i', '/[0-9a-f]{8,}/i', '/\d+/'],
            ['URL', '#', 'N'],
            $this->reason,
        );

        return sha1(implode('|', [
            $this->event, $this->level, (string) $this->code, (string) $this->endpoint, $normalized,
            $this->perDevice ? (string) $this->deviceId : '',
        ]));
    }

    public function toHtml(): string
    {
        $max = (int) config('telegram.max_length', 3800);

        $lines = [
            TelegramFormatter::emoji($this->level)
                . ' <b>' . TelegramFormatter::esc($this->event) . '</b>'
                . ' — <code>' . TelegramFormatter::esc(strtoupper($this->level)) . '</code>',
        ];
        $length = mb_strlen($lines[0]);

        // سطرها فقط تا وقتی اضافه می‌شوند که بودجه اجازه دهد؛ این‌طوری هیچ‌وقت
        // مجبور به بریدن وسط یک تگ نمی‌شویم.
        $row = function (string $label, ?string $value, bool $mono = false) use (&$lines, &$length, $max): void {
            if (blank($value) || $length > $max - 320) {
                return;
            }
            $v = TelegramFormatter::clip(TelegramFormatter::esc(TelegramFormatter::redact($value)), 260);
            $line = '<b>' . TelegramFormatter::esc($label) . ':</b> ' . ($mono ? "<code>{$v}</code>" : $v);
            $lines[] = $line;
            $length += mb_strlen($line) + 1;
        };

        $row('کد', $this->code, true);
        $row('مسیر', $this->endpoint, true);
        $row('دستگاه', TelegramFormatter::deviceRef($this->deviceId), true);
        $row('شرح', $this->reason);

        foreach ($this->extra as $key => $value) {
            if ($value === null || is_scalar($value)) {
                $row((string) $key, $value === null ? null : (string) $value);
            }
        }

        if ($this->repeats > 0) {
            $row('تکرار', $this->repeats . ' بار دیگر از آخرین هشدار');
        }
        $row('ref', $this->ref, true);
        $row('زمان', TelegramFormatter::tehran() . ' (تهران)', true);

        $text = implode("\n", $lines);

        // جزئیات فنی (چند فریم اول) در <pre>، فقط با باقیمانده‌ی بودجه
        if (filled($this->details)) {
            $budget = $max - mb_strlen($text) - 16;
            if ($budget > 120) {
                $body = TelegramFormatter::clip(TelegramFormatter::esc(TelegramFormatter::redact($this->details)), $budget);
                $text .= "\n<pre>" . $body . '</pre>';
            }
        }

        return $text;
    }
}
