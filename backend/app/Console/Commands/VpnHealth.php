<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\Server;
use App\Models\ServerKey;
use App\Services\Panel\PanelDriver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * خرابی‌هایی که استثنا تولید نمی‌کنند و از هندلر خطا رد نمی‌شوند: بی‌کلید، پنل
 * قطع وقتی کسی اپ را باز نکرده، پیکربندی ناامن در production.
 * هر ۵ دقیقه از زمان‌بند (routes/console.php) اجرا می‌شود.
 */
class VpnHealth extends Command
{
    protected $signature = 'vpn:health';

    protected $description = 'بررسی سلامت سرویس و هشدار به ادمین';

    public function handle(): int
    {
        $problems = 0;
        $fail = function (string $code, string $detail) use (&$problems): void {
            $problems++;
            // از stack می‌گذرد پس اگر تلگرام روشن باشد به ادمین می‌رسد (با dedupe)
            Log::critical('health.' . $code, ['code' => $code, 'error' => $detail]);
            $this->error($detail);
        };

        $settings = AppSetting::query()->first();

        if (! ServerKey::active()) {
            $fail('no_key', 'هیچ کلید سرور فعالی نیست — هیچ دستگاهی کانفیگ نمی‌گیرد. دستور vpn:keygen را اجرا کن.');
        }

        if (! $settings?->panelConfigured() && Server::active()->count() === 0) {
            $fail('no_servers', 'نه پنل روشن است نه سرور دستیِ فعالی هست — اپ برای همه خالی است.');
        }

        if ($settings?->panelConfigured()) {
            if (empty($settings->panel_group_ids)) {
                $fail('panel_no_groups', 'هیچ گروهی برای کاربران جدید انتخاب نشده؛ پاسارگارد ساخت کاربر را رد می‌کند.');
            }
            try {
                $this->info(app(PanelDriver::class)->testConnection());
            } catch (\Throwable $e) {
                $fail('panel_unavailable', 'اتصال به پنل برقرار نشد: ' . mb_substr($e->getMessage(), 0, 200));
            }
        }

        if (app()->environment('production') && (config('vpn.attestation.driver') === 'null'
            || ! config('vpn.request.require_signature') || config('app.debug'))) {
            $fail('misconfigured', 'پیکربندی ناامن در production (attestation خاموش، امضا اختیاری یا APP_DEBUG روشن).');
        }

        $problems === 0 ? $this->info('همه‌چیز سالم است.') : $this->warn("{$problems} مشکل پیدا شد.");

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
