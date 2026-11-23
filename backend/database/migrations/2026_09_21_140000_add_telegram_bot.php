<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * بات تلگرام دوطرفه: ادمین از داخل خود بات چت مقصد را تنظیم می‌کند (/setchat) و
 * بات تاپیک‌های «APP | …» را خودش می‌سازد.
 *
 * دریافت دستورها با long polling است نه وب‌هوک: سرور ممکن است از اینترنت در
 * دسترس نباشد، ولی درخواستِ خروجی به تلگرام (یا رله) همیشه ممکن است.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            // شناسه‌های عددی کاربرانی که بات فقط به آن‌ها جواب می‌دهد (با کاما/فاصله)؛
            // خالی = بات به هیچ‌کس جواب نمی‌دهد
            $table->text('telegram_admin_ids')->nullable();
            // {"chat": "-100…", "threads": {"server": 12, …}} — شناسه‌ی چت کنارش است تا
            // تاپیک‌های یک گروهِ قدیمی هرگز برای گروه تازه استفاده نشوند
            $table->json('telegram_topics')->nullable();
            // offset بعدیِ getUpdates؛ پایدار تا هیچ دستوری دو بار اجرا نشود
            $table->unsignedBigInteger('telegram_update_offset')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn(['telegram_admin_ids', 'telegram_topics', 'telegram_update_offset']);
        });
    }
};
