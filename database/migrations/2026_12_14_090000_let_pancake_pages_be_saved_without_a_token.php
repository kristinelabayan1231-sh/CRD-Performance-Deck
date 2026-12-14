<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An unpublished page has no page access token, but its orders still belong in the PC Report and the Daily I.S.:
     * such a page is saved without a token and kept off (never read for engagements).
     */
    public function up(): void
    {
        Schema::table('pancake_pages', function (Blueprint $table) {
            $table->text('access_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Leave the column nullable: pages saved without a token would otherwise stop the rollback.
    }
};
