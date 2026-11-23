<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use Throwable;

/**
 * دسته‌بندی هشدارها و تاپیک‌های فورومِ متناظرشان.
 *
 * نام همه‌ی تاپیک‌ها با «APP» شروع می‌شود تا در گروهی که بات‌ها/تاپیک‌های دیگر
 * هم دارد، معلوم باشد کدام‌ها مال همین سرویس‌اند (و دست‌کاری نشوند).
 */
final class TelegramTopics
{
    /** پیش‌فرضِ همه‌ی رخدادها؛ دسته‌ی ناشناخته هم همین می‌شود. */
    public const DEFAULT = 'server';

    /**
     * رنگ‌ها فقط از فهرستِ مجاز تلگرام‌اند؛ هر عدد دیگری createForumTopic را رد می‌کند.
     *
     * @var array<string, array{name: string, color: int}>
     */
    public const CATEGORIES = [
        'server'   => ['name' => 'APP | خطاهای سرور', 'color' => 16478047], // قرمز
        'app'      => ['name' => 'APP | خطاهای اپ', 'color' => 7322096],     // آبی
        'security' => ['name' => 'APP | امنیت', 'color' => 13338331],        // بنفش
        'ads'      => ['name' => 'APP | پاداش تبلیغ', 'color' => 9367192],   // سبز
    ];

    public static function normalize(?string $category): string
    {
        return isset(self::CATEGORIES[(string) $category]) ? (string) $category : self::DEFAULT;
    }

    public static function name(string $category): string
    {
        return self::CATEGORIES[self::normalize($category)]['name'];
    }

    /**
     * یک تاپیک می‌سازد.
     *
     * @return array{0: int|null, 1: string|null}  [message_thread_id, متن خطا]
     */
    public static function create(TelegramApi $api, string $chatId, string $category): array
    {
        $category = self::normalize($category);
        $res = $api->call('createForumTopic', [
            'chat_id'    => $chatId,
            'name'       => self::CATEGORIES[$category]['name'],
            'icon_color' => self::CATEGORIES[$category]['color'],
        ]);

        $id = $res['ok'] ? ($res['result']['message_thread_id'] ?? null) : null;
        if (! is_int($id) || $id <= 0) {
            return [null, $res['ok'] ? 'پاسخ نامعتبر از تلگرام' : $res['description']];
        }

        return [$id, null];
    }

    /**
     * تاپیک‌های جاافتاده را می‌سازد؛ موجودها دست نمی‌خورند. با اولین خطا می‌ایستد:
     * خطای «دسترسی نداری» برای هر چهار تاپیک یکی است و تکرارش فقط سهمیه می‌سوزاند.
     *
     * @param  array<string, int>  $threads
     * @return array{threads: array<string, int>, created: list<string>, error: string|null}
     */
    public static function ensure(TelegramApi $api, string $chatId, array $threads): array
    {
        $created = [];
        foreach (array_keys(self::CATEGORIES) as $category) {
            if (isset($threads[$category])) {
                continue;
            }
            [$id, $error] = self::create($api, $chatId, $category);
            if ($id === null) {
                return ['threads' => $threads, 'created' => $created, 'error' => $error];
            }
            $threads[$category] = $id;
            $created[] = $category;
        }

        return ['threads' => $threads, 'created' => $created, 'error' => null];
    }

    /**
     * فقط ستون تاپیک‌ها نوشته می‌شود (نه کل ردیف)، تا با ذخیره‌ی هم‌زمانِ فرم پنل
     * چیزی بازنویسی نشود.
     *
     * @param  array<string, int>  $threads
     */
    public static function save(string $chatId, array $threads): void
    {
        rescue(function () use ($chatId, $threads) {
            AppSetting::query()->first()
                ?->forceFill(['telegram_topics' => ['chat' => $chatId, 'threads' => $threads]])
                ->saveQuietly();
        }, report: false);

        TelegramSettings::flush();
    }

    /**
     * تاپیک‌های ذخیره‌شده، فقط اگر مالِ همین چت باشند.
     *
     * @return array<string, int>
     */
    public static function forChat(mixed $stored, ?string $chatId): array
    {
        try {
            if (! is_array($stored) || blank($chatId) || (string) ($stored['chat'] ?? '') !== (string) $chatId) {
                return [];
            }

            $threads = [];
            foreach ((array) ($stored['threads'] ?? []) as $category => $id) {
                if (isset(self::CATEGORIES[$category]) && is_numeric($id) && (int) $id > 0) {
                    $threads[$category] = (int) $id;
                }
            }

            return $threads;
        } catch (Throwable) {
            return [];
        }
    }
}
