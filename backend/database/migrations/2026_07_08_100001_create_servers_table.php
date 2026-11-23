<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');                 // نمایشی، مثل: Germany #1
            $table->string('country_code', 2)->nullable(); // ISO-3166 برای پرچم
            $table->string('country_name')->nullable();
            $table->string('protocol', 20)->default('vless'); // vless|vmess|trojan|shadowsocks
            // فیلد حساس: URI کامل کانفیگ. با کست encrypted روی مدل، در دیتابیس رمز ذخیره می‌شود.
            $table->text('config');
            // متادیتای اختیاری صرفاً برای نمایش در پنل (برای پینگ استفاده نمی‌شود؛ پینگ سمت کلاینت است)
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_premium')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
