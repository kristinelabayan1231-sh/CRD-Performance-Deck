<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pancake Chats → Ready to Order: a chat a CRA marked ready to order, waiting until its order is created in Pancake,
     * or the customer is taken off (not interested, or removed).
     */
    public function up(): void
    {
        Schema::create('pancake_ready_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pancake_inbox_chat_id')->constrained()->cascadeOnDelete();
            $table->string('phone_key', 10)->index();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            // The CRA the order goes in under (seller), picked on Create order.
            $table->foreignId('cra_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open')->index();
            $table->string('reason')->nullable();
            $table->string('pancake_order_id')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_ready_orders');
    }
};
