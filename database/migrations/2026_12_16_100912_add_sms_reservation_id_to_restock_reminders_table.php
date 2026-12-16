<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A follow-up that is a reservation's reserve text (sent on its process day) points to it.
     */
    public function up(): void
    {
        Schema::table('restock_reminders', function (Blueprint $table) {
            $table->foreignId('sms_reservation_id')->nullable()->after('scheduled_by')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('restock_reminders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sms_reservation_id');
        });
    }
};
