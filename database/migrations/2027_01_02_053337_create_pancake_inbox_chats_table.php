<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pancake Chats → Inbox: one row per Pancake conversation of a customer with a phone number and a delivered order,
     * so the list opens from our database. Messages aren't kept: they're read from Pancake when a chat is opened.
     */
    public function up(): void
    {
        Schema::create('pancake_inbox_chats', function (Blueprint $table) {
            $table->id();
            $table->string('page_id')->index();
            $table->string('conversation_id');
            $table->string('customer_name')->nullable();
            $table->string('phone_key', 10)->nullable()->index();
            $table->string('snippet', 500)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->boolean('last_from_customer')->default(true);
            $table->boolean('seen')->default(false);
            $table->json('tags')->nullable();
            $table->timestamps();

            $table->unique(['page_id', 'conversation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_inbox_chats');
    }
};
