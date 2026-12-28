<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Back to the backlog (Dec 2026): a customer texted who never replied and didn't reorder gets a new first text from
     * their CRA's backlog later. recycled_from_id is the text it follows, recycle_number how many times they've gone back.
     */
    public function up(): void
    {
        Schema::table('restock_reminders', function (Blueprint $table) {
            $table->foreignId('recycled_from_id')->nullable()->after('sms_reservation_id')->constrained('restock_reminders')->nullOnDelete();
            $table->unsignedTinyInteger('recycle_number')->default(0)->after('recycled_from_id');
        });
    }

    public function down(): void
    {
        Schema::table('restock_reminders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recycled_from_id');
            $table->dropColumn('recycle_number');
        });
    }
};
