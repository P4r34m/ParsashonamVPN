<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // جفت‌کلید X25519 استاتیک سرور. کلید خصوصی رمزنگاری‌شده at-rest ذخیره می‌شود.
    // فقط کلید عمومی داخل APK قرار می‌گیرد. چرخش با افزودن ردیف جدید انجام می‌شود.
    public function up(): void
    {
        Schema::create('server_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('key_id')->unique(); // شناسه‌ی 4 بایتی داخل envelope
            $table->text('x25519_public');   // base64 (داخل APK)
            $table->text('x25519_secret');   // base64، با کست encrypted رمز می‌شود
            $table->string('status', 10)->default('active'); // active|next|retired
            $table->timestamp('retire_after')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_keys');
    }
};
