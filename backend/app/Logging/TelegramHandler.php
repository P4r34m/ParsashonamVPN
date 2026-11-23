<?php

namespace App\Logging;

use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use App\Services\Telegram\TelegramTopics;
use Illuminate\Support\Facades\Context;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * پلِ بین Log::error() و بات.
 *
 * هر چیزی در این کلاس باید بی‌صدا شکست بخورد: هندلر لاگی که استثنا بدهد،
 * خودِ لاگ‌کردن را از کار می‌اندازد.
 */
class TelegramHandler extends AbstractProcessingHandler
{
    /** عنوانِ خوانا برای کلیدهای لاگی که خودمان می‌نویسیم. */
    private const TITLES = [
        'panel.configs_failed'      => 'پنل در دسترس نیست — کانفیگ کش‌شده/دستی تحویل شد',
        'panel.no_configs'          => 'پنل برای دستگاه کانفیگی نداد',
        'admob.ssv_credit_failed'   => 'پاداش تبلیغ به پنل نرسید (گوگل دوباره تلاش می‌کند)',
        'admob.ssv_keys_fetch_failed' => 'کلیدهای تأیید AdMob دریافت نشد',
        'admob.ssv_credit_uncertain' => 'پاداش تبلیغ نامعلوم ماند — حجم کاربر را دستی بررسی کن',
        'server.config_undecryptable' => 'کانفیگ یک سرور دستی رمزگشایی نشد (APP_KEY عوض شده؟)',
        'api.no_servers'            => 'هیچ کانفیگی برای تحویل نیست',
        'api.no_key'                => 'کلید سرور فعال نیست — هیچ دستگاهی کانفیگ نمی‌گیرد',
        'api.key_corrupt'           => 'کلید/کانفیگ رمزگشایی نشد (APP_KEY عوض شده؟)',
        'api.storage_failure'       => 'خطای دیتابیس',
        'api.misconfigured'         => 'پیکربندی سرور ناقص است',
        'api.panel_unavailable'     => 'پنل VPN در دسترس نیست',
        'api.panel_rejected'        => 'پنل VPN درخواست را رد کرد (کلید API؟)',
        'api.attestation_unavailable' => 'Play Integrity در دسترس نیست — ثبت‌نامِ جدید ممکن نیست',
        'api.server_error'          => 'خطای سرور',
    ];

    /** رخدادهایی که هر دستگاه هشدارِ جدا می‌گیرد (نه یک هشدار + شمارشِ بی‌نام). */
    private const PER_DEVICE = ['admob.ssv_credit_uncertain'];

    public function __construct(private readonly TelegramNotifier $notifier, int|string|Level $level = Level::Error)
    {
        parent::__construct($level, true);
    }

    public function isHandling(LogRecord $record): bool
    {
        if (! parent::isHandling($record)) {
            return false;
        }
        $settings = TelegramSettings::load();

        // کفِ config قفل است؛ تنظیم پنل فقط می‌تواند سخت‌گیرانه‌ترش کند
        return $settings->usable() && TelegramNotifier::passes($record->level->toPsrLogLevel(), $settings->minLevel);
    }

    protected function write(LogRecord $record): void
    {
        try {
            $context = $record->context;
            $exception = $context['exception'] ?? null;
            $isException = $exception instanceof Throwable;

            $this->notifier->notify(new TelegramMessage(
                event: self::TITLES[$record->message] ?? ($isException ? 'خطای سرور' : $record->message),
                level: $record->level->toPsrLogLevel(),
                reason: $isException ? $exception->getMessage() : (string) ($context['error'] ?? $context['detail'] ?? ''),
                code: $isException ? class_basename($exception) : (isset($context['code']) ? (string) $context['code'] : null),
                endpoint: $this->endpoint(),
                deviceId: isset($context['device']) ? (string) $context['device'] : null,
                ref: rescue(fn () => Context::get('ref'), null, false),
                // فقط کلیدهای سفیدشده؛ هرگز کل context (ممکن است هدر/توکن داشته باشد)
                extra: array_filter(
                    array_intersect_key($context, array_flip(['status', 'panel_status', 'app_version', 'key_id'])),
                    fn ($v) => is_scalar($v),
                ),
                details: $isException ? $this->summarize($exception) : null,
                // پاداشِ نامعلوم را ادمین باید برای *هر* دستگاه دستی بررسی کند
                perDevice: in_array($record->message, self::PER_DEVICE, true),
                category: self::category($record->message),
            ));
        } catch (Throwable) {
            // عمداً خالی: لاگ‌کردن نباید هیچ‌وقت درخواست را بترکاند
        }
    }

    /** تاپیک مقصد از روی کلید لاگ: admob.* ← پاداش تبلیغ، بقیه ← خطاهای سرور. */
    private static function category(string $key): string
    {
        return str_starts_with($key, 'admob.') ? 'ads' : TelegramTopics::DEFAULT;
    }

    private function endpoint(): ?string
    {
        try {
            if ($route = Context::get('route')) {
                return (string) $route;
            }

            return app()->runningInConsole()
                ? 'artisan ' . implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 2))
                : request()->method() . ' /' . request()->path();
        } catch (Throwable) {
            return null;
        }
    }

    /** پیام + محل + سه فریم اول. استک کامل در فایل لاگ هست. */
    private function summarize(Throwable $e): string
    {
        $frames = array_slice(explode("\n", $e->getTraceAsString()), 0, 3);

        return basename($e->getFile()) . ':' . $e->getLine() . "\n" . implode("\n", $frames);
    }
}
