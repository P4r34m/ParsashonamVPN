<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use Throwable;

/**
 * عکس لحظه‌ای تنظیمات تلگرام.
 *
 * چرا جدا از مدل؟ این کلاس از داخل هندلر لاگ صدا زده می‌شود:
 *  ۱) اگر دیتابیس همان چیزی است که خراب شده، خواندن تنظیمات نباید استثنا بدهد و
 *     خودِ لاگ‌کردن را بترکاند → همه‌چیز در try و در بدترین حالت «خاموش».
 *  ۲) هرگز AppSetting::current() نه، چون ردیف می‌سازد؛ هندلر لاگ حق نوشتن ندارد.
 *  ۳) یک بار در هر پروسه خوانده می‌شود تا هر Log::error یک کوئری اضافه نزند.
 */
final class TelegramSettings
{
    private static ?self $memo = null;

    /**
     * @param  list<string>  $secrets  مقادیر دقیقی که هرگز نباید در پیام بیایند
     * @param  list<int>  $adminIds  تنها کسانی که بات به آن‌ها جواب می‌دهد
     * @param  array<string, int>  $topics  دسته ← message_thread_id (فقط مالِ همین chatId)
     */
    private function __construct(
        public readonly bool $enabled,
        public readonly ?string $token,
        public readonly ?string $chatId,
        /** تاپیکِ دستیِ قدیمی؛ فقط وقتی تاپیک‌های خودِ بات نیستند */
        public readonly ?string $threadId,
        public readonly string $minLevel,
        public readonly bool $reportClients,
        public readonly string $apiBase,
        public readonly array $secrets,
        public readonly array $adminIds = [],
        public readonly array $topics = [],
        public readonly bool $managed = false,
        public readonly ?string $managedChatId = null,
        public readonly ?int $managedThreadId = null,
    ) {
    }

    public static function load(): self
    {
        return self::$memo ??= self::read();
    }

    /** بعد از ذخیره‌ی فرم فیلامنت (و در تست‌ها) صدا زده می‌شود. */
    public static function flush(): void
    {
        self::$memo = null;
    }

    private static function read(): self
    {
        try {
            $s = AppSetting::query()->first();
            if ($s === null) {
                return self::off();
            }

            // دسترسی به فیلدهای encrypted رمزگشایی می‌کند و اگر APP_KEY عوض شده
            // باشد می‌ترکد؛ برای همین هر دو داخل همین try‌اند.
            $relay = FreeAppRelay::destination();
            $storedToken = rescue(fn () => $s->telegram_bot_token ?: null, null, false);
            $token = $relay === null ? $storedToken : null;
            $panelKey = rescue(fn () => $s->panel_api_key, null, false);
            $chatId = $s->telegram_chat_id ?: null;

            return new self(
                managed: $relay !== null,
                managedChatId: $relay?->chat_id,
                managedThreadId: $relay ? (int) $relay->thread_id : null,
                enabled: (bool) $s->telegram_enabled,
                token: $token,
                chatId: $chatId,
                threadId: $s->telegram_thread_id ?: null,
                minLevel: (string) ($s->telegram_min_level ?: 'error'),
                reportClients: (bool) ($s->telegram_report_clients ?? true),
                apiBase: rtrim((string) ($s->telegram_api_base ?: config('telegram.api_base')), '/'),
                secrets: array_values(array_filter([$storedToken, $panelKey], fn ($v) => is_string($v) && strlen($v) >= 8)),
                adminIds: self::parseAdminIds($s->telegram_admin_ids),
                topics: TelegramTopics::forChat(rescue(fn () => $s->telegram_topics, null, false), $chatId),
            );
        } catch (Throwable) {
            // دیتابیس نیست، جدول هنوز migrate نشده، یا توکن رمزگشایی نشد.
            return self::off();
        }
    }

    private static function off(): self
    {
        return new self(false, null, null, null, 'error', false, (string) config('telegram.api_base'), []);
    }

    public function usable(): bool
    {
        return $this->enabled && ($this->managed || (filled($this->token) && filled($this->chatId)));
    }

    /**
     * بات دستورها را می‌خواند؟ مستقل از «ارسال هشدار»: /setchat باید پیش از روشن
     * کردن هشدارها کار کند. بدون ادمین، بات به هیچ‌کس جواب نمی‌دهد.
     */
    public function botReady(): bool
    {
        return filled($this->token) && $this->adminIds !== [];
    }

    public function isAdmin(mixed $userId): bool
    {
        return is_int($userId) && $userId > 0 && in_array($userId, $this->adminIds, true);
    }

    /**
     * «123, 456 ۷۸۹» → [123, 456, 789]. ارقام فارسی/عربی هم پذیرفته می‌شوند، چون
     * ادمین از گوشی می‌چسباند. عددِ بلندتر از ۱۶ رقم شناسه‌ی تلگرام نیست و دور ریخته می‌شود.
     *
     * @return list<int>
     */
    public static function parseAdminIds(?string $raw): array
    {
        $raw = strtr((string) $raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        preg_match_all('/(?<!\d)\d{1,16}(?!\d)/', $raw, $m);

        return array_values(array_unique(array_filter(array_map('intval', $m[0]), fn (int $id) => $id > 0)));
    }
}
