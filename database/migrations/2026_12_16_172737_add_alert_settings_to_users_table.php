<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each user's sound alert settings (App\Support\CraAlerts::settingsFor): sound on, which alerts, volume, ring again.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('alert_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('alert_settings');
        });
    }
};
