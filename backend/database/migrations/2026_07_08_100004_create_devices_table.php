<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // یک ردیف به ازای هر نصب. در enrollment ساخته می‌شود و کلید عمومی امضای
    // دستگاه (ECDSA P-256 که در TEE/StrongBox تولید شده) را نگه می‌دارد.
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();            // device_id
            $table->text('sign_public')->nullable();  // کلید عمومی P-256 (PEM/base64-DER)
            $table->string('platform', 16)->default('android');
            $table->string('app_version', 32)->nullable();
            $table->string('integrity_level', 40)->nullable(); // MEETS_STRONG_INTEGRITY ...
            $table->string('attest_fingerprint', 128)->nullable(); // برای خوشه‌بندی keybox
            $table->string('watermark', 64)->nullable();  // شناسه‌ی یکتا برای ردیابی نشت
            $table->timestamp('verified_until')->nullable();
            $table->string('status', 12)->default('active'); // active|revoked
            $table->unsignedBigInteger('request_count')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('attest_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
