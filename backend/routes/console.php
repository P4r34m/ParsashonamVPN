<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// سلامت سرویس: چیزهایی که استثنا نمی‌دهند ولی خراب‌اند (پنل قطع، بی‌کلید، …).
// روی سرور یک cron یک‌خطی لازم است: * * * * * php artisan schedule:run
Schedule::command('vpn:health')->everyFiveMinutes()->withoutOverlapping();

// دستورهای ادمین در بات (/setchat، /status، …) با long polling؛ هر اجرا ~۵۵ ثانیه.
// runInBackground: vpn:health و بقیه پشتِ آن منتظر نمانند. withoutOverlapping(5): دو
// getUpdates هم‌زمان نباشد، و اگر پروسه‌ای کشته شد قفلش ۵ دقیقه‌ای آزاد شود نه ۲۴ ساعته.
Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping(5)->runInBackground();

Schedule::call(fn () => DB::table('app_usage_buckets')
    ->where('start', '<', now('Asia/Tehran')->startOfDay()->subDays(29)->timestamp)->delete())
    ->name('purge-app-usage')->timezone('Asia/Tehran')->dailyAt('00:05');
