<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Monolog\Logger as Monolog;
use Throwable;

use function Illuminate\Support\defer;

/**
 * تنها جایی که با API تلگرام حرف می‌زند.
 *
 * سه قانونی که نباید شکسته شوند:
 *  ۱) یک درخواست API هرگز به‌خاطر تلگرام کند یا خراب نمی‌شود: ارسال بعد از
 *     پاسخ (defer)، تایم‌اوت کوتاه، و هر استثنایی بلعیده می‌شود.
 *  ۲) خطای خودِ این کلاس هرگز دوباره وارد کانال لاگی که به تلگرام می‌رود نمی‌شود
 *     (حلقه‌ی بی‌نهایت): قفل $inFlight + فقط Log::channel('single').
 *  ۳) یک کلاینت خراب چت ادمین را پر نمی‌کند: dedupe با اثر انگشت + سقف دقیقه‌ای
 *     + خلاصه‌ی «N هشدار دیگر ارسال نشد».
 *
 * چرا صف نه؟ QUEUE_CONNECTION=database است ولی کارگری اجرا نمی‌شود؛ dispatch()
 * یعنی پیام برای همیشه در جدول jobs می‌ماند. defer() همان پروسه است و بعد از
 * فرستادن پاسخ اجرا می‌شود.
 */
class TelegramNotifier
{
    private static bool $inFlight = false;

    public function notify(TelegramMessage $message): void
    {
        try {
            $settings = TelegramSettings::load();

            if (! $settings->usable() || ! self::passes($message->level, $settings->minLevel)) {
                return;
            }
            if (! $this->firstInWindow($message)) {
                return; // تکراری؛ فقط شمرده شد
            }

            // بحرانی: پروسه ممکن است به terminate نرسد. کنسول: استثنایی که فرمان را
            // می‌کشد *بعد از* CommandFinished گزارش می‌شود و defer دیگر اجرا نمی‌شد؛
            // تأخیر در کنسول هم مهم نیست.
            $inline = self::passes($message->level, (string) config('telegram.blocking_from', 'critical'))
                || (app()->runningInConsole() && ! app()->runningUnitTests());
            if ($settings->managed || $inline) {
                $this->deliver($message);

                return;
            }

            // always: true حیاتی است — InvokeDeferredCallbacks کال‌بک‌های عادی را روی
            // پاسخ‌های ≥۴۰۰ اجرا نمی‌کند، و هشدارها دقیقاً همان‌جا هستند.
            defer(fn () => $this->deliver($message), 'telegram:' . $message->fingerprint(), always: true);
        } catch (Throwable) {
            // اعلان هرگز نباید فراخواننده را بترکاند
        }
    }

    /**
     * پیام آزمایشی با مقادیر داده‌شده (برای دکمه‌ی پنل، پیش از ذخیره).
     *
     * @return string|null  null یعنی موفق؛ رشته یعنی متن خطا
     */
    public function sendTest(
        string $token,
        string $chatId,
        ?string $threadId,
        ?string $apiBase,
        ?string $note = null,
        bool $recordStatus = false,
    ): ?string {
        $html = self::testHtml($note);

        $apiBase = rtrim($apiBase ?: (string) config('telegram.api_base'), '/');

        try {
            $error = $this->post($html, $token, $chatId, $threadId, $apiBase);
        } catch (Throwable $e) {
            // پیام ConnectionException آدرس کامل و در نتیجه توکن را دارد
            $error = 'ارتباط با تلگرام برقرار نشد: ' . self::scrub($e->getMessage(), $token);
        }

        // تستِ مقادیرِ ذخیره‌نشده نباید وضعیتِ «آخرین ارسال» را بازنویسی کند
        if ($recordStatus) {
            $this->remember($error);
        }

        return $error;
    }

    /**
     * پیام آزمایشی با تنظیمات ذخیره‌شده به همه‌ی تاپیک‌ها (یا خودِ چت اگر تاپیکی
     * نیست). از همان مسیرِ هشدار واقعی می‌گذرد، پس تاپیکی که کسی پاک کرده همین‌جا
     * از نو ساخته می‌شود. به «ارسال هشدار» روشن نیاز ندارد: قبل از روشن کردن تست می‌شود.
     *
     * @return array<string, string|null>  برچسب مقصد ← متن خطا (null = رسید)
     */
    public function testSaved(?string $note = null): array
    {
        TelegramSettings::flush();
        $s = TelegramSettings::load();

        if ($s->managed) {
            try {
                FreeAppRelay::enqueue(self::testHtml(TelegramFormatter::redact($note)));

                return ['FreeV2RayBot' => null];
            } catch (Throwable) {
                return ['FreeV2RayBot' => 'ثبت پیام در صف امکان‌پذیر نشد.'];
            }
        }

        if (blank($s->token) || blank($s->chatId)) {
            return ['چت' => 'توکن بات یا چت مقصد تنظیم نشده.'];
        }

        $targets = [];
        foreach (array_keys($s->adminIds === [] && filled($s->threadId) ? [] : $s->topics) as $category) {
            $targets[$category] = TelegramTopics::name($category);
        }
        $targets = $targets ?: [TelegramTopics::DEFAULT => 'چت'];

        $results = [];
        foreach ($targets as $category => $label) {
            $text = trim(($note ?? '') . ($s->topics !== [] ? "\nتاپیک: {$label}" : ''));
            try {
                $results[$label] = $this->route(self::testHtml($text), $category, $s);
            } catch (Throwable $e) {
                $results[$label] = 'ارتباط با تلگرام برقرار نشد: ' . self::scrub($e->getMessage(), (string) $s->token);
            }
        }

        $failed = array_filter($results);
        $this->remember($failed === [] ? null : array_key_first($failed) . ': ' . reset($failed));
        TelegramSettings::flush();

        return $results;
    }

    private static function testHtml(?string $note): string
    {
        return '✅ <b>تست اتصال Parsashonam</b>' . "\n"
            . '<b>محیط:</b> <code>' . TelegramFormatter::esc((string) config('app.env')) . '</code>' . "\n"
            . '<b>زمان:</b> <code>' . TelegramFormatter::esc(TelegramFormatter::tehran()) . '</code> (تهران)'
            . (filled($note) ? "\n\n" . TelegramFormatter::esc($note) : '');
    }

    // ------------------------------------------------------------- تحویل

    private function deliver(TelegramMessage $message): void
    {
        if (self::$inFlight) {
            return;
        }
        TelegramSettings::flush();
        $settings = TelegramSettings::load();
        if (! $settings->usable()) {
            return;
        }

        self::$inFlight = true;
        try {
            if ($this->cooling() || ! $this->withinBudget()) {
                $this->countSuppressed();

                return;
            }

            $html = $message->toHtml();
            if ($suppressed = $this->pullSuppressed()) {
                $html .= "\n<i>و " . $suppressed . ' هشدار دیگر در این بازه ارسال نشد.</i>';
            }

            if ($settings->managed) {
                FreeAppRelay::enqueue($html);
            } else {
                $this->remember($this->route($html, $message->category, $settings));
            }
        } catch (Throwable $e) {
            // محتمل‌ترین خرابی (api.telegram.org فیلتر، رله قطع) همین‌جاست؛ بدون ثبت در
            // وضعیتِ پنل، ادمین «✅ موفق» می‌دید در حالی که همه‌ی هشدارها گم می‌شد.
            $msg = self::scrub($e->getMessage(), (string) $settings->token);
            $this->remember(($e instanceof ConnectionException ? 'ارتباط با تلگرام برقرار نشد: ' : 'ارسال ناموفق: ') . $msg);
            // فقط فایل، و بدون توکن. هرگز Log::error — مستقیم به همین‌جا برمی‌گشت.
            rescue(fn () => Log::channel('single')->warning('telegram delivery failed: ' . $msg), report: false);
        } finally {
            self::$inFlight = false;
        }
    }

    /**
     * مسیریابی: تاپیکِ همان دسته ← تاپیکِ server ← تاپیکِ دستیِ قدیمی ← خودِ چت.
     *
     * اگر کسی تاپیک را پاک کرده باشد، تلگرام «message thread not found» می‌دهد: همان
     * تاپیک یک بار از نو ساخته و پیام یک بار دوباره فرستاده می‌شود (نه بیشتر، تا یک
     * گروهِ خراب حلقه نسازد). اگر ساختن نشد، هشدار در General می‌نشیند نه اینکه گم شود.
     *
     * @return string|null  متن خطا، یا null اگر موفق بود
     */
    private function route(string $html, string $category, TelegramSettings $s): ?string
    {
        // A shared bot has a separate webhook owner. An explicit destination
        // is authoritative, including when Telegram reports it closed or deleted.
        if ($s->adminIds === [] && filled($s->threadId)) {
            return $this->post($html, (string) $s->token, (string) $s->chatId, $s->threadId, $s->apiBase);
        }

        $category = TelegramTopics::normalize($category);
        [$thread, $owner] = match (true) {
            isset($s->topics[$category])               => [$s->topics[$category], $category],
            isset($s->topics[TelegramTopics::DEFAULT]) => [$s->topics[TelegramTopics::DEFAULT], TelegramTopics::DEFAULT],
            filled($s->threadId)                       => [(int) $s->threadId, null],
            default                                    => [null, null],
        };

        $send = fn (?int $t) => $this->post($html, (string) $s->token, (string) $s->chatId, $t === null ? null : (string) $t, $s->apiBase);

        $error = $send($thread);
        if ($error === null || $thread === null) {
            return $error;
        }

        if (preg_match('/message thread not found|TOPIC_DELETED|TOPIC_ID_INVALID/i', $error)) {
            return $send($owner !== null ? $this->recreate($s, $owner, $thread) : $this->dropLegacyThread());
        }
        if (str_contains($error, 'TOPIC_CLOSED')) {
            // کسی تاپیک را بسته؛ هشدار در General بهتر از گم شدن است
            return $send(null);
        }

        return $error;
    }

    /** تاپیکِ پاک‌شده را از نو می‌سازد و ذخیره می‌کند؛ null یعنی «بفرست به خودِ چت». */
    private function recreate(TelegramSettings $s, string $category, int $gone): ?int
    {
        try {
            // بی‌دسترسی/فورومِ خاموش: ده دقیقه دوباره تلاش نکن، تا هر هشدار یک درخواستِ
            // بی‌حاصلِ اضافه نسازد
            if (Cache::has('tg:topic-backoff')) {
                return null;
            }

            // دو پروسه‌ی هم‌زمان نباید دو تاپیکِ هم‌نام بسازند
            $id = Cache::lock('tg:topic-recreate', 20)->get(function () use ($s, $category, $gone) {
                TelegramSettings::flush();
                $fresh = TelegramSettings::load();
                if ((string) $fresh->chatId !== (string) $s->chatId) {
                    return null;
                }
                $current = $fresh->topics[$category] ?? null;
                if ($current !== null && $current !== $gone) {
                    return $current; // پروسه‌ی دیگری همین حالا ساخت
                }

                [$id] = TelegramTopics::create(new TelegramApi((string) $s->token, $s->apiBase), (string) $s->chatId, $category);
                if ($id === null) {
                    Cache::put('tg:topic-backoff', 1, 600);

                    return null;
                }
                TelegramTopics::save((string) $s->chatId, array_replace($fresh->topics, [$category => $id]));

                return $id;
            });

            return is_int($id) ? $id : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** تاپیکِ دستیِ قدیمی دیگر وجود ندارد؛ پاکش کن تا هر هشدار اول به آن نخورد. */
    private function dropLegacyThread(): ?int
    {
        rescue(function () {
            AppSetting::query()->first()?->forceFill(['telegram_thread_id' => null])->saveQuietly();
            TelegramSettings::flush();
        }, report: false);

        return null;
    }

    /** @return string|null  متن خطا، یا null اگر موفق بود */
    private function post(string $html, string $token, string $chatId, ?string $threadId, string $apiBase): ?string
    {
        $payload = [
            'chat_id'              => $chatId,
            'text'                 => $html,
            'parse_mode'           => 'HTML',
            // پیش‌نمایش لینک هم شلوغ می‌کند هم ممکن است آدرس داخلی را fetch کند
            'link_preview_options' => ['is_disabled' => true],
        ];
        if (filled($threadId)) {
            $payload['message_thread_id'] = (int) $threadId;
        }

        $res = Http::timeout((int) config('telegram.timeout', 4))
            ->connectTimeout((int) config('telegram.connect_timeout', 2))
            // فقط قطعی شبکه دوباره تلاش می‌شود؛ ۴۲۹ و ۴۰۰ با retry بدتر می‌شوند
            ->retry(2, 250, fn (Throwable $e) => $e instanceof ConnectionException, throw: false)
            ->asJson()
            ->post("{$apiBase}/bot{$token}/sendMessage", $payload);

        if ($res->status() === 429) {
            // خود تلگرام می‌گوید چقدر ساکت باشیم؛ نادیده گرفتنش کل بات را قفل می‌کند
            $wait = max(1, (int) ($res->json('parameters.retry_after') ?? 5));
            $this->silence($wait);

            return "تلگرام محدودمان کرد (429)؛ {$wait} ثانیه سکوت.";
        }

        if (! $res->successful() || $res->json('ok') !== true) {
            // description از تلگرام یا رله/پراکسی می‌آید و ممکن است آدرس کامل (با توکن) را
            // پژواک کند؛ این متن در پنل، در پاسخ /test به گروه و در telegram_last_error می‌نشیند
            $description = $res->json('description');

            return 'تلگرام رد کرد: ' . mb_substr(self::scrub(is_scalar($description) ? (string) $description : 'HTTP ' . $res->status(), $token), 0, 180);
        }

        return null;
    }

    // ---------------------------------------------------- سطح و سهمیه

    public static function passes(string $level, string $min): bool
    {
        try {
            return Monolog::toMonologLevel($level)->value >= Monolog::toMonologLevel($min)->value;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * اولین رخداد این اثر انگشت در پنجره؟ اگر بله، تکرارهای پنجره‌ی قبل روی همین
     * پیام سوار می‌شود تا ادمین بداند «۴۲ بار دیگر هم شد».
     */
    private function firstInWindow(TelegramMessage $message): bool
    {
        $fp = $message->fingerprint();
        $ttl = (int) config('telegram.dedupe_ttl', 600);

        try {
            if (Cache::add("tg:fp:{$fp}", 1, $ttl)) {
                $message->repeats = (int) (Cache::pull("tg:dup:{$fp}") ?? 0);

                return true;
            }
            Cache::add("tg:dup:{$fp}", 0, $ttl * 6);
            Cache::increment("tg:dup:{$fp}");

            return false;
        } catch (Throwable) {
            return true; // کش خراب است؟ بهتر است هشدار برسد تا نرسد
        }
    }

    private function withinBudget(): bool
    {
        try {
            if (RateLimiter::tooManyAttempts('tg:budget', (int) config('telegram.per_minute', 15))) {
                return false;
            }
            RateLimiter::hit('tg:budget', 60);

            return true;
        } catch (Throwable) {
            return true;
        }
    }

    private function cooling(): bool
    {
        try {
            return (int) (Cache::get('tg:cooldown') ?? 0) > now()->timestamp;
        } catch (Throwable) {
            return false;
        }
    }

    private function silence(int $seconds): void
    {
        rescue(fn () => Cache::put('tg:cooldown', now()->addSeconds($seconds)->timestamp, $seconds + 10), report: false);
    }

    private function countSuppressed(): void
    {
        rescue(function () {
            Cache::add('tg:suppressed', 0, 3600);
            Cache::increment('tg:suppressed');
        }, report: false);
    }

    private function pullSuppressed(): int
    {
        return (int) rescue(fn () => Cache::pull('tg:suppressed') ?? 0, 0, false);
    }

    /** وضعیت آخرین تحویل برای دیدن در پنل. */
    private function remember(?string $error): void
    {
        rescue(function () use ($error) {
            $row = AppSetting::query()->first();
            if ($row === null) {
                return;
            }
            if ($error === null) {
                // حداکثر هر ۵ دقیقه یک UPDATE، نه به ازای هر هشدار
                if (Cache::add('tg:ok-stamp', 1, 300)) {
                    $row->forceFill(['telegram_last_ok_at' => now(), 'telegram_last_error' => null])->saveQuietly();
                }

                return;
            }
            Cache::forget('tg:ok-stamp');
            $row->forceFill(['telegram_last_error' => mb_substr($error, 0, 250)])->saveQuietly();
        }, report: false);
    }

    private static function scrub(string $text, string $token): string
    {
        if ($token !== '') {
            $text = str_replace($token, '[redacted]', $text);
        }

        return mb_substr(TelegramFormatter::redact($text), 0, 200);
    }
}
