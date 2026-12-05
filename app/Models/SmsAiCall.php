<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One call to Claude by the AI follow-up agent (or its Simulation), with its tokens and cost: the monthly spend limit
 * (Settings → SMS Reminders) adds these up.
 */
#[Fillable(['user_id', 'sms_reply_id', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'simulated', 'error'])]
class SmsAiCall extends Model
{
    protected function casts(): array
    {
        return [
            'cost_usd' => 'float',
            'simulated' => 'boolean',
        ];
    }

    /**
     * Dollars spent on AI calls in the current month (Manila time).
     */
    public static function spentThisMonth(): float
    {
        $start = now(config('segmentation.timezone'))->startOfMonth()->utc();

        return (float) static::where('created_at', '>=', $start)->sum('cost_usd');
    }
}
