<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * هویتِ پایدارِ نصب برای ثبت‌نامِ دوباره.
 *
 * بدون این، هر ثبت‌نامِ دوباره (هر ۳۰ روز خودکار، یا با پاک کردن داده‌ی اپ) یک
 * Device تازه و در نتیجه یک کاربرِ پنلِ تازه با سهمیه‌ی کامل می‌ساخت — یعنی
 * گیتِ «حجمت تمام شد، تبلیغ ببین» با یک ثبت‌نامِ دوباره دور زده می‌شد.
 *
 *  sign_pub_hash  همان کلیدِ دستگاه (بعد از انقضای TTL هم می‌ماند) → همان ردیف
 *  install_hash   هشِ ANDROID_ID (پاک کردن داده و نصبِ دوباره را تحمل می‌کند)
 *                 → کاربرِ پنل به ردیفِ تازه منتقل می‌شود
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('sign_pub_hash', 64)->nullable()->index();
            $table->string('install_hash', 64)->nullable()->index();
        });

        // ردیف‌های موجود: هش را پر کن تا ثبت‌نامِ بعدی‌شان همان ردیف را پیدا کند
        DB::table('devices')->whereNotNull('sign_public')->orderBy('id')->chunk(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('devices')->where('id', $row->id)
                    ->update(['sign_pub_hash' => hash('sha256', trim((string) $row->sign_public))]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['sign_pub_hash']);
            $table->dropIndex(['install_hash']);
            $table->dropColumn(['sign_pub_hash', 'install_hash']);
        });
    }
};
