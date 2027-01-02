<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the Pancake Chats AI would do (or did) with one customer message: reply with a shortcut, hand the chat to
     * the CRA, not reply, or take the order. CRAs mark each Right or Wrong in Trial → Review drafts. Nothing writes
     * here until the AI agent is connected.
     */
    public function up(): void
    {
        Schema::create('pancake_ai_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('page_id');
            $table->foreignId('pancake_inbox_chat_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->text('customer_message');
            $table->string('action', 12);
            $table->string('shortcut', 40)->nullable();
            $table->text('draft')->nullable();
            $table->boolean('sent')->default(false);
            $table->string('mark', 8)->nullable();
            $table->string('reason')->nullable();
            $table->text('should_have')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at')->nullable();
            $table->timestamps();

            $table->index(['page_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_ai_drafts');
    }
};
