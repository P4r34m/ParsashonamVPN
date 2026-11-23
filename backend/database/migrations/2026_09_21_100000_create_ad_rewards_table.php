<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * پاداش‌های تبلیغِ تأییدشده (AdMob SSV).
 *
 * transaction_id یکتاست چون گوگل در صورت نگرفتنِ ۲۰۰ تا ۵ بار همان کال‌بک را
 * دوباره می‌فرستد؛ بدون این قید یک تبلیغ چند بار حجم می‌داد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_id', 128)->unique();
            $table->uuid('device_id')->nullable()->index();
            $table->string('ad_unit', 64)->nullable();
            // حجمی که واقعاً اضافه شد؛ صفر یعنی تأیید شد ولی سقف روزانه پر بود
            $table->unsignedBigInteger('bytes')->default(0);
            // pending (ادعا شده، در حال رسیدگی) | granted | capped | unknown_device
            $table->string('outcome', 20);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_rewards');
    }
};
