<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Services\Telegram\TelegramApi;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * دریافت دستورهای ادمین با long polling (getUpdates) — نه وب‌هوک.
 *
 * چرا؟ وب‌هوک یعنی تلگرام باید به سرور ما برسد؛ این سرور ممکن است اصلاً از بیرون
 * در دسترس نباشد، ولی درخواستِ خروجی (مستقیم یا از رله‌ی پنل) همیشه ممکن است.
 *
 * هر دقیقه از زمان‌بند اجرا می‌شود و حدود ۵۵ ثانیه می‌ماند (routes/console.php،
 * با withoutOverlapping تا هیچ‌وقت دو getUpdates هم‌زمان نباشد — تلگرام آن را ۴۰۹
 * می‌کند). بی‌توکن یا بی‌ادمین هیچ درخواستی نمی‌زند. به «ارسال هشدار» ربطی ندارد:
 * /setchat باید پیش از روشن کردن هشدارها کار کند.
 *
 * دو عدد جدا:
 *  - offsetِ درخواست: هر اجرا *بدون* offset شروع می‌شود؛ خودِ تلگرام برای هر بات
 *    می‌داند چه چیزی تأیید شده. عددِ ذخیره‌شده هرگز کورکورانه فرستاده نمی‌شود، چون
 *    اگر مال بات دیگری باشد یا تلگرام شماره‌ها را از نو شروع کرده باشد (بعد از یک
 *    هفته بی‌پیامی، تصادفی)، همه‌ی پیام‌های تازه را دور می‌ریزد و بات برای همیشه کر می‌شود.
 *  - آخرین update اجراشده (در دیتابیس، کنار شناسه‌ی بات): فقط برای اینکه دسته‌ای که
 *    تأییدش نرسید (پروسه وسط کار مُرد) دوباره اجرا نشود.
 */
class TelegramPoll extends Command
{
    /**
     * فقط همین فاصله زیر آخرین update اجراشده «دوباره رسیده» حساب می‌شود (هر getUpdates
     * حداکثر ۱۰۰ تا می‌دهد). خیلی پایین‌تر یعنی دنباله‌ی تازه: اجرا می‌شود، نه دور ریخته.
     */
    private const REPLAY_WINDOW = 100;

    protected $signature = 'telegram:poll
        {--seconds= : مدت کل اجرا به ثانیه (پیش‌فرض از config/telegram.php)}
        {--once : فقط یک دور getUpdates بدون انتظار (برای دیباگ)}';

    protected $description = 'دریافت دستورهای ادمین از بات تلگرام (long polling)';

    private bool $webhookCleared = false;

    public function handle(TelegramBot $bot): int
    {
        TelegramSettings::flush();
        $settings = TelegramSettings::load();
        $api = TelegramApi::fromSettings($settings);

        if ($api === null || ! $settings->botReady()) {
            return self::SUCCESS; // بی‌توکن یا بی‌ادمین: بات خاموش است
        }

        $once = (bool) $this->option('once');
        $deadline = $this->clock() + max(5, (int) ($this->option('seconds') ?: config('telegram.poll_seconds', 55)));
        $botId = (int) $api->botId();
        $handled = $this->loadHandled($botId);
        $confirm = null; // offsetِ درخواست بعدی؛ null = «از اولین تأییدنشده»، به انتخاب خودِ تلگرام

        do {
            if ($this->relayTookOver()) {
                return self::SUCCESS;
            }
            // تلگرام اتصال را تا این مدت باز نگه می‌دارد و به محض رسیدن پیام جواب می‌دهد؛
            // چند ثانیه حاشیه تا اجرای بعدیِ زمان‌بند با این یکی هم‌پوشانی نداشته باشد
            $wait = $once ? 0 : max(0, min((int) config('telegram.poll_timeout', 20), (int) floor($deadline - $this->clock()) - 5));
            $started = $this->clock();

            $res = $this->fetch($api, array_filter([
                'offset'          => $confirm,
                'timeout'         => $wait,
                'allowed_updates' => ['message'],
            ], fn ($v) => $v !== null), $wait + 10);

            if ($this->relayTookOver()) {
                return self::SUCCESS;
            }

            if (! $res['ok']) {
                $this->markPoll($res['description']);
                // ۴۰۱/۴۰۴: توکن باطل. ۴۰۹ (بعد از حذف وب‌هوک): پولرِ دیگری با همین توکن
                // فعال است. در هر دو، تکرار در همین دقیقه فقط سهمیه می‌سوزاند.
                if (in_array($res['status'], [401, 404, 409], true)) {
                    return self::FAILURE;
                }
                $this->pause($res['retry_after'] ?? 5, $deadline);

                continue;
            }
            $this->markPoll(null);

            $ran = 0;
            foreach (is_array($res['result']) ? $res['result'] : [] as $update) {
                $id = is_array($update) ? ($update['update_id'] ?? null) : null;
                if (! is_int($id) || $id <= 0) {
                    continue;
                }

                // هر update دیده‌شده — اجراشده یا نه — در درخواست بعد تأیید می‌شود؛ وگرنه
                // تلگرام همان دسته را بی‌وقفه برمی‌گرداند و حلقه بی‌مکث می‌چرخید
                $confirm = max($confirm ?? 0, $id + 1);

                if ($handled > $id && $handled - $id <= self::REPLAY_WINDOW) {
                    continue; // همین را قبلاً اجرا کرده‌ایم (تأییدش نرسیده بود)
                }

                // اول ذخیره، بعد اجرا: دستوری که وسط کار بترکد (یا پروسه را بکشد) در دور
                // بعد دوباره و دوباره اجرا نمی‌شود. شناسه‌ی خیلی کوچک‌تر (بات تازه یا
                // شماره‌گذاریِ از نو) همین‌جا مبنای تازه می‌شود.
                $handled = $id + 1;
                $this->saveHandled($handled, $botId);

                // دستورِ قبلی ممکن است تنظیمات را عوض کرده باشد (/setchat)
                TelegramSettings::flush();
                $bot->handle($update);
                $ran++;
            }

            // رله‌ای که long poll (یا offset) را نمی‌فهمد فوراً جواب می‌دهد؛ بدون این مکث
            // حلقه در ثانیه ده‌ها درخواست می‌زد و تلگرام ۴۲۹ می‌داد
            if ($ran === 0 && $this->clock() - $started < 1) {
                $this->pause(2, $deadline);
            }
        } while (! $once && $deadline - $this->clock() > 6);

        // دسته‌ی آخر همین حالا تأیید شود، نه در اجرای بعد (که بدون offset شروع می‌شود)
        if ($confirm !== null && ! $this->relayTookOver()) {
            $api->call('getUpdates', ['offset' => $confirm, 'timeout' => 0, 'limit' => 1, 'allowed_updates' => ['message']], 10);
        }

        return self::SUCCESS;
    }

    private function relayTookOver(): bool
    {
        TelegramSettings::flush();

        return TelegramSettings::load()->managed;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{ok: bool, status: int, result: mixed, description: string, retry_after: int|null}
     */
    private function fetch(TelegramApi $api, array $params, int $timeout): array
    {
        $res = $api->call('getUpdates', $params, $timeout);

        // ۴۰۹ یعنی روی همین بات وب‌هوک فعال است (مثلاً از یک نصب قبلی) و تا وقتی هست
        // getUpdates هرگز کار نمی‌کند. فقط یک بار در هر اجرا حذفش می‌کنیم؛ صف پیام‌ها
        // دور ریخته نمی‌شود. «terminated by other getUpdates» یعنی پولرِ دیگر، نه وب‌هوک.
        if ($res['status'] === 409 && ! $this->webhookCleared && ! $this->relayTookOver()
            && ! str_contains(strtolower($res['description']), 'other getupdates')) {
            $this->webhookCleared = true;
            $api->call('deleteWebhook', ['drop_pending_updates' => false]);
            $res = $api->call('getUpdates', $params, $timeout);
        }

        return $res;
    }

    /** آخرین update اجراشده + ۱؛ اگر مال بات دیگری است (توکن عوض شده) صفر. */
    private function loadHandled(int $botId): int
    {
        $row = rescue(fn () => AppSetting::query()->toBase()->first(['telegram_update_offset', 'telegram_update_bot_id']), null, false);

        return $row !== null && (int) $row->telegram_update_bot_id === $botId
            ? (int) $row->telegram_update_offset
            : 0;
    }

    private function saveHandled(int $offset, int $botId): void
    {
        // toBase: فقط همین دو ستون، بی updated_at و بی رویدادهای مدل
        rescue(fn () => AppSetting::query()->toBase()->update([
            'telegram_update_offset' => $offset,
            'telegram_update_bot_id' => $botId,
        ]), report: false);
    }

    /** برای پنل: آیا cron واقعاً این فرمان را اجرا می‌کند و آخرین بار چه شد. */
    private function markPoll(?string $error): void
    {
        rescue(function () use ($error) {
            Cache::put('tg:poll:seen', now()->timestamp, 86400);
            $error === null ? Cache::forget('tg:poll:error') : Cache::put('tg:poll:error', mb_substr($error, 0, 200), 86400);
        }, report: false);
    }

    private function pause(int $seconds, float $deadline): void
    {
        if ($this->option('once')) {
            return;
        }
        $seconds = (int) min($seconds, max(0, floor($deadline - $this->clock()) - 1));
        if ($seconds > 0) {
            Sleep::for($seconds)->seconds();
        }
    }

    /** ساعتِ Carbon نه microtime: در تست با Sleep::fake جلو می‌رود و حلقه قطعی تمام می‌شود. */
    private function clock(): float
    {
        return Carbon::now()->getPreciseTimestamp(3) / 1000;
    }
}
