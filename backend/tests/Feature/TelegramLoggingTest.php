<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TelegramLoggingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456789:AAEEtesttesttesttesttesttesttest';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        AppSetting::current()->update([
            'telegram_enabled'   => true,
            'telegram_bot_token' => self::TOKEN,
            'telegram_chat_id'   => '-1001234567890',
            'telegram_min_level' => 'error',
            'panel_api_key'      => 'pg_key_SECRETVALUE123',
        ]);
        TelegramSettings::flush();
    }

    protected function tearDown(): void
    {
        TelegramSettings::flush();
        parent::tearDown();
    }

    private function critical(string $reason): void
    {
        // بحرانی = ارسال درجا، بدون نیاز به پایان درخواست (defer)
        app(TelegramNotifier::class)->notify(new TelegramMessage(event: 'تست', level: 'critical', reason: $reason));
    }

    public function test_user_text_is_escaped_and_secrets_are_redacted(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->critical('<script>x</script> & pg_key_SECRETVALUE123 vless://uuid@host:443?x=1 ' . self::TOKEN);

        Http::assertSent(function (Request $r) {
            $text = $r['text'];

            return $r['parse_mode'] === 'HTML'
                && str_contains($text, '&lt;script&gt;')
                && str_contains($text, '&amp;')
                && ! str_contains($text, 'SECRETVALUE')
                && ! str_contains($text, 'vless://')
                && ! str_contains($text, 'AAEEtest')
                && mb_strlen($text) <= 4096;
        });
    }

    public function test_identical_errors_are_sent_once_per_window_and_repeats_are_counted(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        foreach (range(1, 5) as $i) {
            $this->critical("پنل قطع شد، تلاش {$i}");
        }
        Http::assertSentCount(1);

        // پنجره تمام شد → پیام بعدی تعداد تکرارهای سرکوب‌شده را دارد
        Cache::forget('tg:fp:' . (new TelegramMessage(event: 'تست', level: 'critical', reason: 'پنل قطع شد، تلاش 9'))->fingerprint());
        $this->critical('پنل قطع شد، تلاش 9');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => str_contains($r['text'], '4 بار دیگر'));
    }

    public function test_below_min_level_is_not_sent(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        app(TelegramNotifier::class)->notify(new TelegramMessage(event: 'x', level: 'warning', reason: 'y'));

        Http::assertNothingSent();
    }

    public function test_disabled_in_panel_sends_nothing_even_from_log_error(): void
    {
        AppSetting::current()->update(['telegram_enabled' => false]);
        TelegramSettings::flush();
        Http::fake();

        Log::critical('boom');

        Http::assertNothingSent();
    }

    public function test_log_calls_reach_telegram_through_the_stack(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        Log::critical('panel.configs_failed', ['error' => 'connection refused']);

        Http::assertSent(fn (Request $r) => str_contains($r['text'], 'پنل در دسترس نیست')
            && str_contains($r['text'], 'connection refused'));
    }

    public function test_telegram_outage_never_breaks_the_caller_and_never_leaks_the_token(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot' . self::TOKEN . '/sendMessage'));

        $this->critical('خطا');
        $error = app(TelegramNotifier::class)->sendTest(self::TOKEN, '-100123456', null, null);

        $this->assertNotNull($error);
        $this->assertStringNotContainsString('AAEEtest', $error);
        $this->assertStringNotContainsString('AAEEtest', (string) AppSetting::current()->fresh()->telegram_last_error);
    }

    public function test_rate_limit_from_telegram_silences_further_sends(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'parameters' => ['retry_after' => 30]], 429)]);

        $this->critical('اول');
        $this->critical('دوم'); // در مهلت سکوت: فرستاده نمی‌شود، فقط شمرده می‌شود

        Http::assertSentCount(1);
        $this->assertSame(1, (int) Cache::get('tg:suppressed'));
    }
}
