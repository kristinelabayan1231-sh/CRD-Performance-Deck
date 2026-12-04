<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each CRA's shift (supervisor, Dec 4, 2026): display name => [start, end], Manila time.
     *
     * @var array<string, array{string, string}>
     */
    private const SHIFTS = [
        'Regina' => ['06:00', '15:00'],
        'July Ann' => ['06:00', '15:00'],
        'Lhea' => ['13:00', '22:00'],
        'Joanna Rose' => ['13:00', '22:00'],
    ];

    /**
     * The AI follow-up agent (SmsAiAgent): a CRA's switch and shift hours, what the AI made of each reply, which texts
     * the AI sent, each product's notes the AI answers from, customers a CRA took over, and every AI call's cost.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('sms_ai_enabled')->default(false);
            $table->string('shift_start', 5)->nullable();
            $table->string('shift_end', 5)->nullable();
        });

        // The CRAs' shifts; a CRA is matched by display name, and only when exactly one active CRA has it.
        $craRole = DB::table('roles')->where('slug', 'cra')->value('id');
        $cras = DB::table('users')->where('role_id', $craRole)->where('is_active', true)->get(['id', 'display_name']);
        foreach (self::SHIFTS as $name => [$start, $end]) {
            $matches = $cras->filter(fn (object $cra) => mb_strtolower(trim((string) $cra->display_name)) === mb_strtolower($name));
            if ($matches->count() !== 1) {
                Log::warning('AI agent set-up: CRA not matched for a shift', ['name' => $name, 'matches' => $matches->count()]);

                continue;
            }
            DB::table('users')->where('id', $matches->first()->id)->update(['shift_start' => $start, 'shift_end' => $end]);
        }

        Schema::table('sms_replies', function (Blueprint $table) {
            $table->string('ai_category')->nullable();
            $table->text('ai_summary')->nullable();
            $table->timestamp('ai_read_at')->nullable();
        });

        Schema::table('sms_messages', function (Blueprint $table) {
            $table->boolean('is_ai')->default(false);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->text('ai_notes')->nullable();
        });

        Schema::create('sms_ai_takeovers', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sms_ai_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sms_reply_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model');
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->boolean('simulated')->default(false);
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_ai_calls');
        Schema::dropIfExists('sms_ai_takeovers');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('ai_notes'));
        Schema::table('sms_messages', fn (Blueprint $table) => $table->dropColumn('is_ai'));
        Schema::table('sms_replies', fn (Blueprint $table) => $table->dropColumn(['ai_category', 'ai_summary', 'ai_read_at']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['sms_ai_enabled', 'shift_start', 'shift_end']));
    }
};
