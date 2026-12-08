<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Dec 8 SMS strategy: a template's ticked promos ({promos}: null = all in effect), when a YES got its next-day nudge,
 * and where a reason not to order came from (the AI, or the CRA's call after a YES).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_templates', function (Blueprint $table) {
            $table->json('promo_ids')->nullable();
        });

        Schema::table('sms_replies', function (Blueprint $table) {
            $table->timestamp('nudged_at')->nullable();
        });

        Schema::table('sms_decline_reasons', function (Blueprint $table) {
            $table->string('source', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sms_decline_reasons', function (Blueprint $table) {
            $table->dropColumn('source');
        });

        Schema::table('sms_replies', function (Blueprint $table) {
            $table->dropColumn('nudged_at');
        });

        Schema::table('sms_templates', function (Blueprint $table) {
            $table->dropColumn('promo_ids');
        });
    }
};
