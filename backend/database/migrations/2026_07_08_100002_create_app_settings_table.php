<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // تنظیمات ریموت اپ: تک‌ردیفی. اپ در هر اجرا از /api/v1/settings می‌خواند.
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            // نسخه و اجبار بروزرسانی
            $table->string('min_version')->default('1.0.0');   // نسخه‌های پایین‌تر مجبور به آپدیت
            $table->string('latest_version')->default('1.0.0');
            $table->boolean('force_update')->default(false);
            $table->string('update_url')->nullable();
            // شناسه‌های ادموب (ریموت تا بدون آپدیت اپ قابل تعویض باشند)
            $table->string('admob_banner_id')->nullable();
            $table->string('admob_interstitial_id')->nullable();
            $table->string('admob_rewarded_id')->nullable();
            $table->boolean('ads_enabled')->default(true);
            // اطلاع‌رسانی و نگهداری
            $table->text('announcement')->nullable();
            $table->boolean('announcement_enabled')->default(false);
            $table->boolean('maintenance_mode')->default(false);
            $table->string('maintenance_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
