<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the app read in a reply and did about it: the day the customer asked to be texted again (still has stock,
     * later) and what happened to their follow-ups ("Next follow-up moved to Dec 16").
     */
    public function up(): void
    {
        Schema::table('sms_replies', function (Blueprint $table) {
            $table->date('follow_up_on')->nullable()->after('kind');
            $table->string('action')->nullable()->after('follow_up_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sms_replies', function (Blueprint $table) {
            $table->dropColumn(['follow_up_on', 'action']);
        });
    }
};
