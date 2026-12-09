<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Settings → SMS Reminders → AI conversation flow: the draft (number null) and every published version of the
     * texts, timing and routes supervisors edit (SmsAiFlowSettings).
     */
    public function up(): void
    {
        Schema::create('sms_ai_flow_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('number')->nullable()->unique();
            $table->json('settings');
            $table->string('note', 250)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_ai_flow_versions');
    }
};
