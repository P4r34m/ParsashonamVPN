<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * کانفیگ‌های «عمومی» (سرورهای دستیِ بخشِ سرورها) کنارِ کانفیگِ شخصیِ پنل.
 *
 * پیش‌فرض خاموش: وقتی پنل روشن است هر دستگاه فقط کانفیگِ شخصیِ خودش را می‌گیرد، مگر
 * ادمین خودش بخواهد عمومی‌ها هم بمانند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->boolean('public_servers_with_panel')->default(false);
            // فقط وقتی قبلی روشن است معنا دارد: کاربرِ بی‌حجم هنوز به عمومی‌ها وصل شود؟
            $table->boolean('public_servers_when_exhausted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn(['public_servers_with_panel', 'public_servers_when_exhausted']);
        });
    }
};
