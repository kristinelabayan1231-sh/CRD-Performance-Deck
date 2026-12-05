<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each CRA's own promos per product (SMS Templates → Promos by product), which the AI follow-up agent offers when
     * a customer says yes, and her promo message ({promos} becomes the promos in effect).
     */
    public function up(): void
    {
        Schema::create('sms_promos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedInteger('price');
            $table->unsignedSmallInteger('quantity');
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'product_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('sms_promo_body')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sms_promo_body');
        });

        Schema::dropIfExists('sms_promos');
    }
};
