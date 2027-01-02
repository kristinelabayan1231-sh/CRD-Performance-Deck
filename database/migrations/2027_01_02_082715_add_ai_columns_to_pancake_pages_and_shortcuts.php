<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pancake Chats → Settings: each page's AI agent mode (off, drafts = writes replies for review and sends nothing,
     * live), and which Team "/" shortcuts the AI may send, with a note on when. The AI agent isn't connected yet.
     */
    public function up(): void
    {
        Schema::table('pancake_pages', function (Blueprint $table) {
            $table->string('ai_mode', 12)->default('off');
        });

        Schema::table('pancake_shortcuts', function (Blueprint $table) {
            $table->boolean('ai_allowed')->default(false);
            $table->string('ai_when', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pancake_pages', function (Blueprint $table) {
            $table->dropColumn('ai_mode');
        });

        Schema::table('pancake_shortcuts', function (Blueprint $table) {
            $table->dropColumn(['ai_allowed', 'ai_when']);
        });
    }
};
