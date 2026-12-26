<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A CRA's phone paused for texts up to this day (Manila): nothing is sent from it before then, and it sends again by
 * itself on that day (Settings → SMS Reminders). Null = not paused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('sms_paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sms_paused_until');
        });
    }
};
