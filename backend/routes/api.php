<?php

use App\Http\Controllers\Admin\AnnouncementImageController;
use App\Http\Controllers\Api\AdsController;
use App\Http\Controllers\Api\ClientReportController;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\EnrollController;
use App\Http\Controllers\Api\QuotaController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\UsageController;
use App\Http\Controllers\Api\TutorialController;
use App\Http\Controllers\Api\SupportController;
use Illuminate\Support\Facades\Route;

/*
 * محدودیت‌های per-IP.
 *
 * هشدار: throttle عددی بدون پیشوند کلیدِ «sha1(دامنه|IP)» می‌سازد، پس دو throttle
 * تودرتو یک شمارنده را می‌شمردند: سقفِ ۱۵تاییِ ثبت‌نام با هر درخواستِ دیگرِ همان IP
 * پر می‌شد (و هر درخواستِ ثبت‌نام دو بار شمرده می‌شد → عملاً ۷). سومین پارامتر
 * پیشوندِ کلید است؛ هر سقف باید پیشوندِ خودش را داشته باشد.
 *
 * سقف‌ها عمداً گشاده‌اند: اپ از داخلِ تونل با سرور حرف می‌زند، پس همه‌ی کاربرانِ یک
 * سرور VPN (و CGNAT اپراتورها) پشتِ یک IPاند. مسیرهای امضاشده سقفِ per-device
 * هم دارند (DeviceRequestGuard) و per-IP فقط سپرِ آخر است.
 */
Route::prefix('v1')->middleware('throttle:600,1,v1')->group(function () {

    // تنظیمات ریموت اپ (هر اجرا)
    Route::get('announcement/images/{name}', [AnnouncementImageController::class, 'show'])
        ->where('name', '[a-f0-9]{64}\.(jpg|png|webp)')->name('announcement.image');
    Route::get('tutorials/browse', [TutorialController::class, 'browse']);
    Route::get('tutorials', [TutorialController::class, 'index']);
    Route::get('tutorials/{id}', [TutorialController::class, 'show'])->whereNumber('id');
    Route::get('tutorials/videos/{file}', [TutorialController::class, 'video'])
        ->where('file', '[0-9a-f-]{36}\.mp4')->name('tutorial.video');
    Route::get('settings', SettingsController::class);

    // ثبت‌نام دستگاه (یک‌بار در هر نصب) — لایه L3؛ سقفِ جدا و سخت‌تر ضد farming
    Route::middleware('throttle:30,1,enroll')->group(function () {
        Route::get('enroll/challenge', [EnrollController::class, 'challenge']);
        Route::post('enroll', [EnrollController::class, 'enroll']);
    });

    // دریافت کانفیگ‌ها (هر اجرا) — مسیر داغ، پاکت double-DH
    Route::post('configs', ConfigController::class);
    Route::post('usage', UsageController::class);
    Route::post('support/history', [SupportController::class, 'history']);
    Route::post('support/diagnostics/respond', [SupportController::class, 'respondToDiagnostics']);
    Route::post('support/send', [SupportController::class, 'send']);

    // وضعیت سهمیه و sub_version — اپ مرتب می‌پرسد؛ سبک و بدون کانفیگ
    Route::post('quota', QuotaController::class);

    // بلیتِ تبلیغ جایزه‌دار (امضاشده توسط دستگاه) — به‌عنوان user_id به AdMob داده می‌شود
    Route::post('ads/ticket', [AdsController::class, 'ticket']);

    // گزارش خطای سمت اپ — امضاشده؛ سقف per-device داخل کنترلر، اینجا سقف per-IP
    Route::middleware('throttle:30,1,report')->post('client-report', ClientReportController::class);
});

// کال‌بکِ امضاشده‌ی گوگل (AdMob SSV) — عمداً بیرون از گروهِ بالا.
// throttle آن گروه بر پایه‌ی IP است و کال‌بک‌های گوگل از چند IP محدود می‌آیند؛
// ۴۲۹ یعنی گوگل ۵ بار تکرار می‌کند و بعد پاداش کاربر برای همیشه گم می‌شود.
// اعتبار از امضای ECDSA می‌آید، نه از محدودیت نرخ.
Route::get('v1/ads/ssv', [AdsController::class, 'ssv'])->middleware('throttle:600,1');

require __DIR__.'/admin-api.php';
