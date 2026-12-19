<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supervisor's "Remind CRA" on a customer left waiting (HandOverClock): when and by whom.
     */
    public function up(): void
    {
        Schema::table('sms_replies', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable();
            $table->foreignId('reminded_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sms_replies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reminded_by');
            $table->dropColumn('reminded_at');
        });
    }
};
