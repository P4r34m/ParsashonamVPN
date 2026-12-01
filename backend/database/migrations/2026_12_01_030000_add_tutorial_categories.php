<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorial_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('tutorial_categories')->restrictOnDelete();
            $table->string('title', 160);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['parent_id', 'sort_order', 'id']);
        });
        Schema::table('tutorials', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->constrained('tutorial_categories')->restrictOnDelete();
            $table->index(['category_id', 'is_published', 'sort_order', 'id'], 'tutorials_category_order');
        });
    }

    public function down(): void
    {
        Schema::table('tutorials', function (Blueprint $table) {
            $table->dropIndex('tutorials_category_order');
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::dropIfExists('tutorial_categories');
    }
};
