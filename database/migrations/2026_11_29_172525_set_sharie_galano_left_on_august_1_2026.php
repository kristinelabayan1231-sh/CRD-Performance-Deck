<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Sharie Galano was added (inactive, 2026-11-12) only for her June and July 2026 Actual Income sheet cards, so her
     * disabled day read as Nov 12 and she counted as an active CRA in every month before it (Actual Income, Monthly MNI,
     * Daily I.S. shares). She left before August: disabled from Aug 1, 2026 (Manila), so July is her last month.
     */
    public function up(): void
    {
        DB::table('users')->where('email', 'sharie.galano@crd-deck.invalid')->where('is_active', false)
            ->update(['deactivated_at' => CarbonImmutable::parse('2026-08-01 00:00', 'Asia/Manila')->utc()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('users')->where('email', 'sharie.galano@crd-deck.invalid')->where('is_active', false)
            ->update(['deactivated_at' => DB::raw('created_at')]);
    }
};
