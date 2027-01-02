<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pancake Chats "/" shortcuts: saved replies typed as /keyword. user_id null = Team (edited by supervisors),
     * otherwise that person's own. A person's own shortcut wins over the Team one with the same keyword.
     */
    public function up(): void
    {
        Schema::create('pancake_shortcuts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('keyword', 40);
            $table->text('text');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'keyword']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pancake_shortcuts');
    }
};
