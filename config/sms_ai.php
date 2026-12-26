<?php

/*
 * The AI follow-up agent (App\Services\SmsAiAgent): it sends each CRA's follow-up templates and answers customers' replies
 * every day within 'hours' (her shift only times her Ready to order calls). Claude only reads what a reply means; every text it sends is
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

    // When the agent sends texts and answers replies, every day (Manila). Replies after it wait for the next morning.
    'hours' => ['06:00', '22:00'],

    // A shift when the CRA has none set (Ready to order: a YES is due for her call within call_within_minutes of it).
    'default_shift' => ['06:00', '15:00'],

    // Customers waiting on their CRA (a YES, or a reply the AI handed to her), timed in minutes of her shift
    // (HandOverClock): her bell rings again at ring_again_minutes; at team_minutes it's overdue and goes to the
    // supervisors picked in Settings → SMS Reminders. Only replies from the last `days` days count.
    'escalation' => ['ring_again_minutes' => 30, 'team_minutes' => 60, 'days' => 7],

    // A customer who said YES and has no order by the next day gets one nudge text (from this hour, Manila).
    'nudge_from' => '09:00',

    // A customer quiet mid-order (promos, "same as last?", the order confirmation) gets follow-up 1 this many minutes after
    // the AI's last text, follow-up 2 the next day from nudge_from; quiet after both, the 9 PM check gives them to the CRA.
    'quiet_follow_up_minutes' => 120,

    // Defaults of the website switches (Settings → SMS Reminders).
    'trackers' => ['exclusive' => true, 'segmentation' => false],
    'monthly_limit_usd' => 4,

    // How many earlier texts of the conversation the AI reads.
    'history' => 20,

    // How many changes to a confirmed order the AI takes; the next one goes to the CRA.
    'changes' => 1,

    // Days to the next follow-up when a customer says no (asked why) or later, with no date of their own. Still has stock
    // keeps the follow-ups on day 3, 7 and 14.
    'follow_up_days' => ['no' => 7, 'later' => 7],

    // The order confirmation (FINAL ORDER REQUEST): its title, lines in order (each from their last Pancake order or
    // their pick), the Delivery Days line and the last line. Supervisors change it in AI conversation flow → Order format.
    'confirmation' => [
        'title' => 'FINAL ORDER REQUEST',
        'lines' => [
            ['key' => 'name', 'label' => 'Name', 'on' => true],
            ['key' => 'address', 'label' => 'Address', 'on' => true],
            ['key' => 'landmark', 'label' => 'Landmark', 'on' => true],
            ['key' => 'contact', 'label' => 'Contact Number', 'on' => true],
            ['key' => 'order', 'label' => 'Order', 'on' => true],
            ['key' => 'total', 'label' => 'Total Bill', 'on' => true],
        ],
        'delivery_label' => 'Delivery Days',
        'delivery_on' => true,
        'closing' => 'Reply YES po kung tama, o i-text ang babaguhin. - {cra_name}',
    ],

    // Delivery days in the order confirmation, by the province of their address (Pancake's province name). A province
    // in no list is NCR / Luzon; no province at all uses 'unknown'. Supervisors change them in AI conversation flow.
    'area_labels' => ['ncr_luzon' => 'NCR / Luzon', 'visayas' => 'Visayas', 'mindanao' => 'Mindanao'],
    'delivery_days' => [
        'ncr_luzon' => [2, 3],
        'visayas' => [3, 5],
        'mindanao' => [7, 10],
        'unknown' => [3, 5],
    ],
    'provinces' => [
        'visayas' => ['aklan', 'antique', 'capiz', 'guimaras', 'iloilo', 'negros occidental', 'negros oriental', 'bohol', 'cebu', 'siquijor',
            'biliran', 'eastern samar', 'leyte', 'northern samar', 'samar', 'western samar', 'southern leyte'],
        'mindanao' => ['zamboanga del norte', 'zamboanga del sur', 'zamboanga sibugay', 'bukidnon', 'camiguin', 'lanao del norte', 'lanao del sur',
            'misamis occidental', 'misamis oriental', 'davao de oro', 'compostela valley', 'davao del norte', 'davao del sur', 'davao occidental',
            'davao oriental', 'cotabato', 'north cotabato', 'sarangani', 'south cotabato', 'sultan kudarat', 'agusan del norte', 'agusan del sur',
            'dinagat islands', 'surigao del norte', 'surigao del sur', 'basilan', 'maguindanao', 'maguindanao del norte', 'maguindanao del sur',
            'sulu', 'tawi tawi'],
    ],

    // Every text the AI sends besides the promo message (SmsAiOrderFlow). {first_name} and {cra_name} as in templates;
    // {last_order}, {lines}, {total}, {name}, {address} and {date} where shown. Prices go out as P899 (GSM, 160 per SMS).
    'texts' => [
        'same_as_last' => 'Salamat po {first_name}! Same po ba sa last order ninyo: {last_order}? Reply YES po kung same, o i-text kung ano at ilan ang gusto ninyo. - {cra_name}',
        // The order confirmation's Total Bill (orders are always free shipping): total_promo when every item is a promo,
        // else total_no_promo; its Delivery Days line from their province (delivery_days below).
        'total_promo' => 'Php {amount} (FREE SHIPPING)',
        'total_no_promo' => 'Personal order assistant will call you to confirm total bill.',
        'delivery_days' => 'MINIMUM OF {min} - MAXIMUM OF {max} DAYS',
        'confirmed' => 'Salamat po {first_name}! May tatawag po sa inyo na personal order assistant para i-process ang order ninyo. - {cra_name}',
        'hand_over' => 'Sige po {first_name}, may tatawag po sa inyo na personal order assistant para masagot ito at ma-process ang order ninyo. Salamat po!',
        // A hand-over with no order going, only when they asked for a call (feedback, questions, complaints and vague
        // replies get no text).
        'hand_over_other' => 'Sige po {first_name}, may tatawag po sa inyo na personal order assistant para masagot ito. Salamat po!',
        'ask_why' => 'Sige po {first_name}, salamat sa sagot. Pwede po malaman kung bakit hindi muna kayo o-order? Para po mas mapabuti namin ang serbisyo. - {cra_name}',
        // Their follow-up is still set (Follow up again), just not mentioned.
        'thanks_reason' => 'Naiintindihan po namin, salamat sa pag-share! - {cra_name}',
        'later' => 'Salamat {first_name}. Text ka lang dito sa number na to kapag gusto mo na umorder. - {cra_name}',
        // They'll text us themselves: their follow-up is still set, but the text doesn't say when.
        'will_text' => 'Okay {first_name}. Text ka lang kapag gusto mo na umo order. Paki save ng number na ito - {cra_name}',
        'already_ordered' => 'Salamat po {first_name}! - {cra_name}',
        // A reply that's only a greeting ("Hello", "Hi po", "Good morning"): asks after their product and invites an order;
        // a yes then gets the promos. Without promos in effect for them: greeting_no_promo.
        'greeting' => 'Hello {first_name}! Kumusta po ang {product} nyo? May promo po kami ngayon, baka po gusto nyo umorder kung ubos na po ang stock nyo. Reply YES lang po kung gusto nyo. - {cra_name}',
        'greeting_no_promo' => 'Hello {first_name}! Kumusta po ang {product} nyo? Baka po gusto nyo umorder ulit kung ubos na po ang stock nyo. Reply YES lang po kung gusto nyo. - {cra_name}',
        'opt_out' => 'Sige po, hindi na po namin kayo ite-text. Salamat po!',
        // STOP: they're opted out at once and asked why once; their answer gets no reply ("may stock pa" goes back on the
        // follow-ups: day 3, 7 and 14).
        'stop_ask' => 'Noted po, hindi na po namin kayo ite-text. Pwede po bang malaman bakit? 1) May stock pa po 2) Hindi na kailangan 3) Iba pa',
        // "Yes" to a list of promos: which one, asked once.
        'which_promo' => 'Salamat po! Alin po ang gusto ninyo: {choices}? Reply {numbers} lang po.',
        // A YES with no order by the next day.
        'yes_nudge' => 'Hi {first_name}, tuloy pa po ba ang order ninyo? Reply YES at may tatawag po na personal order assistant para i-process ito. Salamat po!',
        // Quiet mid-order: follow-up 1 and 2, by where they stopped (never the order confirmation again).
        'quiet_follow_ups' => [
            'offered' => ['Hello po, alin po sa promo ang kukunin nyo? o ilang bottle po ang gusto nila kunin?', 'Hello po, follow up ko lang po kung ilang bottle ang order nila?'],
            'asked_same' => ['Hello po, same po ba sa last order ang kukunin nyo? o ilang bottle po ang gusto nila kunin?', 'Hello po, follow up ko lang po kung ilang bottle ang order nila?'],
            'confirming' => ['Hi {first_name}! confirm na po ba ito?', 'Hello po, pa reply nalang po ng Yes or Ok to confirm na tama ang details at mai process ko na po ito.'],
        ],
        'wrong_number' => 'Pasensya na po sa abala, hindi na po namin ite-text ang number na ito.',
    ],

    // The feedback survey (SmsSurveys): a reply that's feedback on the product ("walang bisa") gets no answer on the day;
    // on Sunday (no list texts go out) the CRA's phone asks 5 questions in two texts, per_phone customers each Sunday,
    // oldest first. A survey started is finished whatever day they answer; no answer in expires_days closes it.
    'survey' => [
        'per_phone' => 5,
        'hours' => ['09:00', '18:00'],
        'expires_days' => 7,
        'texts' => [
            'first' => "Hi {first_name}, pasensya na po sa naging experience mo sa {product}. Gusto po naming malaman ang opinyon mo para ma-improve pa namin ito. Pakisagot lang po ang 2 tanong na ito:\n\n1. Gaano ka kasatisfied sa produkto? 1 (hindi talaga) hanggang 5 (sobrang satisfied)\n2. Gaano mo na katagal itong ginagamit? A) wala pang 1 linggo B) 1-2 linggo C) 3-4 linggo D) mahigit 1 buwan\n\nHalimbawa ng sagot: 2 B\n- {cra_name}",
            'second' => "Salamat po, {first_name}! 3 huling tanong na lang po:\n\n3. Nasunod mo ba ang tamang paggamit na nakasulat sa instructions? OO o HINDI\n4. May napansin ka bang kahit maliit na pagbabago? OO o HINDI\n5. Gusto mo bang tawagan ka ng aming product specialist para matulungan ka? OO o HINDI\n\nHalimbawa ng sagot: OO HINDI OO\n- {cra_name}",
            // Part of an answer missing: asked once, only for what's missing ({questions}: "tanong 2", "tanong 4 at 5").
            'ask_again' => 'Salamat po! Pakisagot lang po ang {questions}. - {cra_name}',
            'thanks_call' => 'Salamat po sa oras mo, {first_name}! Malaking tulong ito sa amin. Tatawagan ka ni {cra_name} sa lalong madaling panahon.',
            'thanks' => 'Salamat po sa oras mo, {first_name}! Malaking tulong ito sa amin. - {cra_name}',
        ],
    ],
];
