<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('free_app_relay', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('chat_id', 32)->nullable();
            $table->unsignedBigInteger('thread_id')->nullable();
        });
        DB::table('free_app_relay')->insert(['id' => 1]);

        Schema::create('free_app_notifications', function (Blueprint $table) {
            $table->id();
            $table->text('html');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('free_app_notifications');
        Schema::dropIfExists('free_app_relay');
    }
};
