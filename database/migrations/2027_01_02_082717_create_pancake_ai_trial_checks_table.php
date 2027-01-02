<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A trial's daily checks, ticked by a supervisor: each item OK or a problem (with a note), and complaints. */
    public function up(): void
    {
        Schema::create('pancake_ai_trial_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pancake_ai_trial_id')->constrained()->cascadeOnDelete();
            $table->date('checked_on');
            $table->json('results');
            $table->unsignedSmallInteger('complaints')->default(0);
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['pancake_ai_trial_id', 'checked_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_ai_trial_checks');
    }
};
