<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignUuid('device_id')->unique()->constrained()->cascadeOnDelete();
        });
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $table->string('role', 8);
            $table->uuid('client_id');
            $table->text('text');
            $table->timestamp('created_at');
            $table->timestamp('delivered_at')->nullable();
            $table->unique(['conversation_id', 'role', 'client_id']);
            $table->index(['conversation_id', 'id']);
            $table->index(['role', 'delivered_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
    }
};
