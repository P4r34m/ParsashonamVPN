<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // شناسه‌ی چرخش کانفیگ‌ها. با هر بار تغییر لیست، از پنل +۱ می‌شود تا زیرمجموعه‌ها
    // و کش کلاینت باطل شوند (anti-rollback: مقدار همیشه صعودی).
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('config_rotation_id')->default(1)->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn('config_rotation_id');
        });
    }
};
