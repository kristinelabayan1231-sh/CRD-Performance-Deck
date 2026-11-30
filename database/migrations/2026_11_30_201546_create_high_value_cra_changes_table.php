<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each saved High AOV / VIP CRA moved to the customer's own CRA by orders (customers.high_value_follows_owner), with the
     * CRA it had: customers:restore-high-value-cras puts those back if the rule is switched off.
     */
    public function up(): void
    {
        Schema::create('high_value_cra_changes', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key')->index();
            $table->foreignId('from_cra_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_cra_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('high_value_cra_changes');
    }
};
