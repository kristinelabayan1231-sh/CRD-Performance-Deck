<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The AI follow-up agent taking an order by text (SmsAiOrderFlow): where it is with each customer (promos sent,
     * asked about the last order, confirmation sent, asked why not), the reasons customers give for not ordering (for
     * analytics), and which order drafts the AI prepared (AI-assisted, on the site only).
     */
    public function up(): void
    {
        Schema::create('sms_ai_flows', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restock_reminder_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 20);
            $table->json('offered')->nullable();
            $table->json('items')->nullable();
            $table->json('form')->nullable();
            $table->unsignedTinyInteger('changes')->default(0);
            $table->foreignId('order_draft_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('sms_decline_reason_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('sms_decline_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sms_reply_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 30)->index();
            $table->text('reason')->nullable();
            $table->timestamps();
        });

        Schema::table('order_drafts', function (Blueprint $table) {
            $table->boolean('is_ai')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('order_drafts', function (Blueprint $table) {
            $table->dropColumn('is_ai');
        });
        Schema::dropIfExists('sms_decline_reasons');
        Schema::dropIfExists('sms_ai_flows');
    }
};
