<?php

/*
 * The AI follow-up agent (App\Services\SmsAiAgent): it sends each CRA's follow-up templates during her shift and answers
 * customers' replies with Claude. Website switches (which trackers, monthly spend limit, what it may answer on its own)
 * are in Settings → SMS Reminders; a CRA's own switch and shift on her AI agent tab.
 */
return [
    // Claude model and effort for reading and answering a reply. Prices are dollars per million tokens (input, output).
    'model' => env('SMS_AI_MODEL', 'claude-haiku-5-5'),
    'effort' => env('SMS_AI_EFFORT', 'medium'),
    'max_tokens' => 2000,
    'prices' => [
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50], // prompts up to 100K tokens; ours are ~2K
    ],

    // Replies are answered between these times every day (Manila time), whatever the CRA's shift.
    'reply_from' => '06:00',
    'reply_until' => '22:00',

    // Pacing so a phone's SIM isn't flagged: a random gap between texts, a cap per 30 minutes and per day.
    'gap_minutes' => [2, 5],
    'per_30_minutes' => 12,
    'daily_follow_ups' => 120,

    // A shift when the CRA has none set.
    'default_shift' => ['06:00', '15:00'],

    // Defaults of the website switches (Settings → SMS Reminders).
    'trackers' => ['exclusive' => true, 'segmentation' => false],
    'monthly_limit_usd' => 4,

    // How many earlier texts of the conversation the AI reads.
    'history' => 20,
];
