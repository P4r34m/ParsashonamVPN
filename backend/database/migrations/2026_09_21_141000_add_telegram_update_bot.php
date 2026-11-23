<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * offsetِ getUpdates فقط برای همان باتی معنا دارد که آن را داده: update_id های بات
 * دیگر (توکن در پنل عوض شده) دنباله‌ی جدایی‌اند. شناسه‌ی بات کنار offset ذخیره می‌شود
 * تا عددِ بات قبلی هرگز باعث نشود دستورهای بات تازه «قبلاً دیده‌شده» حساب شوند.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            // بخش عددیِ توکن (قبل از «:»)؛ همان باتی که telegram_update_offset مال اوست
            $table->unsignedBigInteger('telegram_update_bot_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn('telegram_update_bot_id');
        });
    }
};
