<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Pancake Chats → Trial: a page's AI trial, day 1 to `days`, until it ends or the AI is turned off. */
    public function up(): void
    {
        Schema::create('pancake_ai_trials', function (Blueprint $table) {
            $table->id();
            $table->string('page_id');
            $table->date('starts_on');
            $table->unsignedTinyInteger('days')->default(7);
            $table->unsignedTinyInteger('complaint_limit')->default(2);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('stopped_at')->nullable();
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stop_reason')->nullable();
            $table->timestamps();

            $table->index('page_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_ai_trials');
    }
};
