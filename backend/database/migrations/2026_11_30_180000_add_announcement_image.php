<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->text('announcement_image_url')->nullable();
            $table->boolean('entry_banner_enabled')->default(false);
            $table->text('entry_banner_text')->nullable();
            $table->text('entry_banner_image_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn(['announcement_image_url', 'entry_banner_enabled', 'entry_banner_text', 'entry_banner_image_url']);
        });
    }
};
