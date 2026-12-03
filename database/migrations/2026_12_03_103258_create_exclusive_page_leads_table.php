<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leads from an unpublished page's old orders (leads:import-page), each set aside for one exclusive CRA: they reach
     * that CRA's lists a daily share at a time (exclusive_leads.page_leads), and no other CRA takes them.
     */
    public function up(): void
    {
        Schema::create('exclusive_page_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('page_id');
            $table->timestamps();
            $table->index(['user_id', 'page_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exclusive_page_leads');
    }
};
