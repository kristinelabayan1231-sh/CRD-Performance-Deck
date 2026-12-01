<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every CRA can work from the Exclusive Lead Tracker, moved in and out by date without touching earlier days:
     * users.exclusive_from / exclusive_until hold the current (or planned) stint's lead days, exclusive_periods the ones
     * before it. Each exclusive CRA has their own POS order tag; the CRA already exclusive keeps the configured one.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('exclusive_until')->nullable()->after('exclusive_from');
            $table->unsignedBigInteger('exclusive_tag_id')->nullable()->after('exclusive_until');
            $table->string('exclusive_tag_name')->nullable()->after('exclusive_tag_id');
        });

        Schema::create('exclusive_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();
            $table->index(['user_id', 'starts_on']);
        });

        DB::table('users')->whereNotNull('exclusive_from')->update([
            'exclusive_tag_id' => (int) config('exclusive_leads.order_tag.id'),
            'exclusive_tag_name' => (string) config('exclusive_leads.order_tag.name'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('exclusive_periods');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['exclusive_until', 'exclusive_tag_id', 'exclusive_tag_name']);
        });
    }
};
