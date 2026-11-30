<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Console\Command;

/** تست از خود سرور، با تنظیمات ذخیره‌شده در پنل (برای وقتی پنل بالا نمی‌آید). */
class TelegramTest extends Command
{
    protected $signature = 'telegram:test {--text= : متن دلخواه}';

    protected $description = 'ارسال پیام آزمایشی به چت ادمین با تنظیمات فعلی پنل';

    public function handle(TelegramNotifier $notifier): int
    {
        TelegramSettings::flush();
        $s = TelegramSettings::load();

        if (! $s->managed && (blank($s->token) || blank($s->chatId))) {
            $this->error('توکن بات یا شناسه‌ی چت در پنل ادمین (تنظیمات ← اعلان تلگرام) خالی است؛ چت را می‌شود با فرستادن /setchat به بات تنظیم کرد.');

            return self::FAILURE;
        }

        // به همه‌ی تاپیک‌های ساخته‌شده (یا خودِ چت اگر تاپیکی نیست)، از همان مسیرِ هشدار واقعی
        $results = $notifier->testSaved($this->option('text') ?: 'پیام آزمایشی از خط فرمان سرور.');

        foreach ($results as $label => $error) {
            $error === null ? $this->info($s->managed ? 'پیام در صف FreeV2RayBot ثبت شد.' : "{$label}: ارسال شد.") : $this->error("{$label}: {$error}");
        }

        if (array_filter($results) !== []) {
            return self::FAILURE;
        }

        if (! $s->enabled) {
            $this->warn('توجه: ارسال خودکار هشدارها در پنل هنوز خاموش است.');
        }

        return self::SUCCESS;
    }
}
