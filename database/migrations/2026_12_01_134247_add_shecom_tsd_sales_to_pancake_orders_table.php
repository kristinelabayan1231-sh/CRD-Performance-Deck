<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shecom's sales on the order's rows processed by another department (the child row, e.g. a Telesales add-on): 0
     * when Shecom lists the order with none, null until the order is synced again. Those add-ons are TSD's sale, not
     * the CRA's, so the CRA's product split leaves them out.
     */
    public function up(): void
    {
        Schema::table('pancake_orders', function (Blueprint $table) {
            $table->decimal('shecom_tsd_sales', 12, 2)->nullable()->after('shecom_sales');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pancake_orders', function (Blueprint $table) {
            $table->dropColumn('shecom_tsd_sales');
        });
    }
};
