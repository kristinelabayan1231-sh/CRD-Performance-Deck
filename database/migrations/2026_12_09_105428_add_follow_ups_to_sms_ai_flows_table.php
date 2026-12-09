<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer who goes quiet mid-order (promos, "same as last?", the order confirmation) gets two follow-up texts before
 * the CRA takes them: how many went out and when the last one did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_ai_flows', function (Blueprint $table) {
            $table->unsignedTinyInteger('follow_ups')->default(0);
            $table->timestamp('followed_up_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sms_ai_flows', function (Blueprint $table) {
            $table->dropColumn(['follow_ups', 'followed_up_at']);
        });
    }
};
