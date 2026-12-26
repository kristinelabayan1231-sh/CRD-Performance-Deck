<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The feedback survey (SmsSurveys): a customer whose reply was feedback on the product ("walang bisa") is asked 5
 * questions on a Sunday, in two texts. Their answers are kept here, even when they stop answering halfway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_surveys', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key', 20)->index();
            $table->string('phone_number', 30);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restock_reminder_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sms_reply_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('waiting')->index();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->char('weeks', 1)->nullable();
            $table->boolean('followed_use')->nullable();
            $table->boolean('noticed_change')->nullable();
            $table->boolean('wants_call')->nullable();
            $table->boolean('asked_again')->default(false);
            $table->timestamp('first_sent_at')->nullable();
            $table->timestamp('second_sent_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_surveys');
    }
};
