<?php

/*
 * The AI follow-up agent (App\Services\SmsAiAgent): it sends each CRA's follow-up templates and answers customers' replies
 * during her shift (Settings → SMS Reminders → CRA shifts). Claude only reads what a reply means; every text it sends is
 * one of the texts below (SmsAiOrderFlow) or the CRA's own promo message. Website switches (which trackers, monthly spend limit, what it may answer on its own)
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

    // Pacing so a phone's SIM isn't flagged: a random gap between texts and a cap per 30 minutes. Through the shift it sends
    // as many as that allows, up to the phone's daily limit (Texts today → daily limit, 250–300).
    'gap_minutes' => [2, 5],
    'per_30_minutes' => 12,

    // Days back the agent still sends a carried-over text (today's first); older ones wait for the CRA to send by hand.
    'carry_days' => 2,

    // A shift when the CRA has none set.
    'default_shift' => ['06:00', '15:00'],

    // Defaults of the website switches (Settings → SMS Reminders).
    'trackers' => ['exclusive' => true, 'segmentation' => false],
    'monthly_limit_usd' => 4,

    // How many earlier texts of the conversation the AI reads.
    'history' => 20,

    // How many changes to a confirmed order the AI takes; the next one goes to the CRA.
    'changes' => 1,

    // Days to the next follow-up when a customer says no (asked why), or still has stock, with no date of their own.
    'follow_up_days' => ['no' => 7, 'has_stock' => 14, 'later' => 7],

    // Every text the AI sends besides the promo message (SmsAiOrderFlow). {first_name} and {cra_name} as in templates;
    // {last_order}, {lines}, {total}, {name}, {address} and {date} where shown. Prices go out as P899 (GSM, 160 per SMS).
    'texts' => [
        'same_as_last' => 'Salamat po {first_name}! Same po ba sa last order ninyo: {last_order}? Reply YES po kung same, o i-text kung ano at ilan ang gusto ninyo. - {cra_name}',
        'confirmation' => "Order confirmation po:\nName: {name}\nAddress: {address}\n{lines}\nTotal: {total} + shipping fee\nReply YES po kung tama, o i-text ang babaguhin. - {cra_name}",
        'confirmed' => 'Salamat po {first_name}! May tatawag po sa inyo na personal order assistant para i-process ang order ninyo at i-confirm ang shipping fee. - {cra_name}',
        'hand_over' => 'Sige po {first_name}, may tatawag po sa inyo na personal order assistant para masagot ito at ma-process ang order ninyo. Salamat po!',
        // A hand-over with no order going (a question, a complaint, a reply it can't read).
        'hand_over_other' => 'Sige po {first_name}, may tatawag po sa inyo na personal order assistant para masagot ito. Salamat po!',
        'ask_why' => 'Sige po {first_name}, salamat sa sagot. Pwede po malaman kung bakit hindi muna kayo o-order? Para po mas mapabuti namin ang serbisyo. - {cra_name}',
        'thanks_reason' => 'Naiintindihan po namin, salamat sa pag-share! Ite-text ko po kayo ulit sa {date}. - {cra_name}',
        'later' => 'Sige po {first_name}, salamat! Ite-text ko po kayo ulit sa {date}. - {cra_name}',
        'already_ordered' => 'Salamat po {first_name}! - {cra_name}',
        'opt_out' => 'Sige po, hindi na po namin kayo ite-text. Salamat po!',
        'wrong_number' => 'Pasensya na po sa abala, hindi na po namin ite-text ang number na ito.',
    ],
];
