<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A locked Actual Income month: the copy of its cards saved when it was locked, shown from then on so nothing moves.
     */
    public function up(): void
    {
        Schema::create('actual_income_locks', function (Blueprint $table) {
            $table->id();
            $table->date('month')->unique();
            $table->json('cards');
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('actual_income_locks');
    }
};
