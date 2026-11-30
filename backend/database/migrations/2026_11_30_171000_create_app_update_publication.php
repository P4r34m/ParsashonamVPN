<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('app_update_publication', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('status', 16);
            $table->string('version')->nullable();
            $table->string('message');
        });
        DB::table('app_update_publication')->insert(['id' => 1, 'status' => 'idle', 'message' => 'هنوز درخواستی ثبت نشده است.']);
    }

    public function down(): void
    {
        Schema::dropIfExists('app_update_publication');
    }
};
