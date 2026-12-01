<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->string('kind', 24)->default('text');
            $table->uuid('request_id')->nullable();
            $table->json('levels')->nullable();
            $table->string('diagnostic_status', 8)->nullable();
            // A request has one support prompt and at most one user decision.
            $table->unique(['conversation_id', 'request_id', 'role'], 'support_diagnostic_decision');
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropUnique('support_diagnostic_decision');
            $table->dropColumn(['kind', 'request_id', 'levels', 'diagnostic_status']);
        });
    }
};
