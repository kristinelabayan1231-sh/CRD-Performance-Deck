<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supervisor who also sells counts as a CRA in the sales figures (Running Sales, CRD Board) from this day.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('sells_as_cra_from')->nullable()->after('pancake_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sells_as_cra_from');
        });
    }
};
