<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اعلان تلگرام برای ادمین + گزارش خطای سمت اپ.
 *
 * همه‌ی تنظیمات در دیتابیس‌اند نه .env: ادمین برای عوض کردن چت مقصد یا خاموش
 * کردن هشدارها نباید به سرور SSH بزند. پیش‌فرض خاموش است؛ هیچ پیامی تا وقتی
 * ادمین در پنل روشن نکند فرستاده نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->boolean('telegram_enabled')->default(false);
            // text چون مقدار رمزنگاری‌شده از خود توکن بلندتر است (مثل panel_api_key)
            $table->text('telegram_bot_token')->nullable();
            // رشته نه عدد: شناسه‌ی گروه/کانال منفی و بزرگ است (-100…)
            $table->string('telegram_chat_id', 32)->nullable();
            // گروهِ فورومی: هشدارها در همین تاپیک می‌نشینند
            $table->string('telegram_thread_id', 16)->nullable();
            $table->string('telegram_min_level', 16)->default('error');
            $table->boolean('telegram_report_clients')->default(true);
            // اگر سرور به api.telegram.org نمی‌رسد: آدرس یک رله
            $table->string('telegram_api_base')->nullable();
            // تا ادمین در پنل ببیند آخرین تحویل موفق کی بوده / چرا شکست خورد
            $table->timestamp('telegram_last_ok_at')->nullable();
            $table->string('telegram_last_error')->nullable();
        });

        Schema::create('client_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('device_id')->nullable()->index();
            $table->string('code', 64)->index();
            $table->string('app_version', 32)->nullable();
            $table->string('message', 500);
            $table->text('stack')->nullable();
            // یک باگ = یک ردیف؛ تکرارها فقط hits را بالا می‌برند
            $table->string('fingerprint', 40)->unique();
            $table->unsignedInteger('hits')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn([
                'telegram_enabled', 'telegram_bot_token', 'telegram_chat_id',
                'telegram_thread_id', 'telegram_min_level', 'telegram_report_clients',
                'telegram_api_base', 'telegram_last_ok_at', 'telegram_last_error',
            ]);
        });

        Schema::dropIfExists('client_reports');
    }
};
