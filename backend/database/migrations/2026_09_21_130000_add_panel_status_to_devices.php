<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آخرین وضعیتِ دانسته‌ی کاربرِ پنل روی خودِ دستگاه.
 *
 * کشِ کاربر ۳۰ ثانیه و last_good هفت روز است؛ اگر پنل قطع شود و هیچ‌کدام نباشد،
 * بدون این ستون نمی‌دانستیم کاربر «بی‌حجم» بوده و سرورهای دستیِ بی‌سهمیه را به او
 * می‌دادیم.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('panel_status', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('panel_status');
        });
    }
};
