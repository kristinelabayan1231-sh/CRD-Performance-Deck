<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reserve (Conversations, the Exclusive Lead Tracker's customer panel): a customer who will order on a later day.
     * They wait in Ready to order; on process_on a reserve text asks them to reply YES. Closed by an order, Not
     * interested or Cancel reservation.
     */
    public function up(): void
    {
        Schema::create('sms_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key')->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reserved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('process_on');
            $table->string('note', 200)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_reason')->nullable();
            $table->timestamps();

            $table->index(['closed_at', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_reservations');
    }
};
