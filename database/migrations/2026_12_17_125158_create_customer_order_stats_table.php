<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_order_stats', function (Blueprint $table) {
            $table->string('phone_key', 20)->primary();
            $table->unsignedSmallInteger('orders')->default(0);
            $table->unsignedSmallInteger('returned')->default(0);
            $table->unsignedInteger('spent')->default(0);
            $table->date('last_ordered_on')->nullable();
            $table->unsignedSmallInteger('gap_days')->nullable();
            $table->date('rhythm_until')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_stats');
    }
};
