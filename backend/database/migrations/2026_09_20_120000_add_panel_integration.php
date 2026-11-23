<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اتصال به پنل VPN (پاسارگارد) + سیستم سهمیه.
 *
 * تصمیم: همه‌ی تنظیمات در دیتابیس و قابل ویرایش از پنل ادمین‌اند، نه در .env —
 * چون ادمین نباید برای عوض کردن حجم هر تبلیغ به سرور SSH بزند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            // --- اتصال به پنل ---
            $table->boolean('panel_enabled')->default(false);
            $table->string('panel_driver')->default('pasarguard');
            $table->string('panel_base_url')->nullable();
            // متن است چون مقدار رمزنگاری‌شده از خود کلید بلندتر می‌شود
            $table->text('panel_api_key')->nullable();
            $table->json('panel_group_ids')->nullable();

            // --- اشتراک پیش‌فرضِ کاربر تازه ---
            $table->unsignedBigInteger('panel_default_quota_bytes')->default(10 * 1024 * 1024 * 1024); // ۱۰ گیگ
            $table->unsignedInteger('panel_default_period_days')->default(30);
            // اگر true، کاربر on_hold ساخته می‌شود و مدت از «اولین اتصال» شروع می‌شود
            $table->boolean('panel_start_on_first_use')->default(true);

            // --- تمدید ---
            $table->boolean('panel_renew_on_open')->default(true);
            // پیش از تمدید، لینک و UUIDها چرخانده شوند تا دسترسی‌های پخش‌شده بمیرند
            $table->boolean('panel_rotate_on_renew')->default(true);
            $table->boolean('panel_reset_usage_on_renew')->default(true);

            // --- پاداش تبلیغ ---
            $table->unsignedBigInteger('ad_reward_bytes')->default(500 * 1024 * 1024); // ۵۰۰ مگ
            $table->unsignedInteger('ad_daily_cap')->default(10);
        });

        Schema::table('devices', function (Blueprint $table) {
            // نگاشت هر دستگاهِ ثبت‌نام‌شده به یک کاربر روی پنل
            $table->unsignedBigInteger('panel_user_id')->nullable()->index();
            $table->string('panel_username')->nullable()->unique();
            /**
             * با هر چیزی که کانفیگ‌های قبلی را باطل می‌کند یکی زیاد می‌شود
             * (revoke_sub، تغییر گروه، تمدید). اپ همین عدد را نگه می‌دارد و فقط
             * وقتی فرق کرد سراغ endpoint سنگینِ کانفیگ می‌رود.
             */
            $table->unsignedInteger('panel_sub_version')->default(0);
            $table->timestamp('panel_synced_at')->nullable();

            // سقف روزانه‌ی تبلیغ، بدون نیاز به جدول جدا
            $table->unsignedInteger('ads_watched_today')->default(0);
            $table->date('ads_day')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'panel_enabled', 'panel_driver', 'panel_base_url', 'panel_api_key',
                'panel_group_ids', 'panel_default_quota_bytes', 'panel_default_period_days',
                'panel_start_on_first_use', 'panel_renew_on_open', 'panel_rotate_on_renew',
                'panel_reset_usage_on_renew', 'ad_reward_bytes', 'ad_daily_cap',
            ]);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn([
                'panel_user_id', 'panel_username', 'panel_sub_version',
                'panel_synced_at', 'ads_watched_today', 'ads_day',
            ]);
        });
    }
};
