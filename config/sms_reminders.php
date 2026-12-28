<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SMS Reminders
    |--------------------------------------------------------------------------
    |
    | Texts sent from each CRA's own phone (their MacroDroid phone link,
    | Settings → Call Recordings) to the customers on their tracker list for
    | the day, so a text can take the place of a call.
    |
    */

    // The MacroDroid webhook identifier of the "Send reminder" macro: the phone link with its last part swapped for this.
    'webhook_identifier' => 'sms',

    // Texts go out only in these windows (Manila), until Settings → SMS Reminders changes them; what's left after the
    // last window waits for the next day. Short windows with a break look less like a mass blast to the telcos.
    // At one text a minute, a 2½-hour window sends the 150 a window of the daily cap below.
    'sending_windows' => [
        ['from' => '08:30', 'until' => '11:00'],
        ['from' => '13:30', 'until' => '16:00'],
    ],

    // A CRA's own sending windows have to fall between these hours (Manila). Texts a CRA types by hand (Conversations,
    // the Text button) go out at any hour.
    'manual_hours' => ['from' => '08:00', 'until' => '20:00'],

    // Defaults until set in Settings → SMS Reminders. The daily cap is shared between the windows, each window half list
    // texts and half follow-ups (a kind with nothing waiting leaves its share to the other); what isn't sent carries over.
    'send_time' => '08:30',
    'daily_cap' => 300,

    // Days back a carried-over text is still queued automatically (Send now, automatic sending, the AI agent); older ones
    // stay on the list for the CRA to tick and send by hand. The queue never holds more than the day's limit left.
    'carry_days' => 2,

    // A phone that doesn't answer is tried again after this many minutes, at most this many times.
    'retry_minutes' => 5,
    'max_attempts' => 3,

    // A text handed to a phone that hasn't confirmed it went out (POST /api/sms-sent) within this many minutes is failed.
    'confirm_minutes' => 15,

    // Customer types a template can be for: key => label.
    'customer_types' => [
        'first' => 'First reorder',
        'repeat' => 'Repeat',
        'vip' => 'High AOV / VIP',
        'cold' => 'Cold',
    ],

    // Placeholders a template can use: placeholder => what it becomes.
    'placeholders' => [
        '{first_name}' => 'Customer\'s first name',
        '{product}' => 'Product(s) running out',
        '{run_out_date}' => 'Out-of-stock date on the tracker list, e.g. 27 Oct',
        '{cra_name}' => 'Your name in texts (set it above)',
        '{promos}' => 'The promos you tick, numbered (first-time buyer texts and follow-ups)',
        '{reserved_on}' => 'The day they reserved, e.g. Dec 14 (Reserve texts only)',
    ],

    // Follow-ups of any kind (automatic ones, the AI's "later" ones, quiet-order follow-ups, YES nudges, Schedule
    // follow-up): off since Dec 2026, so only first texts and promos go out. Reserve texts still go on their day.
    'follow_ups' => (bool) env('SMS_FOLLOW_UPS', false),

    // Each phone's daily limit: backlog_per_day texts for earlier days' customers never texted (older than carry_days),
    // the rest for the current list, most likely to reorder first. Either one fills the other's room when it runs out.
    'backlog_per_day' => 10,

    // Back to the backlog (follow-ups off): a customer texted who never replied (no text back, no call of 10 s or more),
    // didn't reorder and isn't opted out or high RTS goes back into their CRA's backlog after_days days after the text,
    // after the never-texted ones. Once back, again_after_days after that text; at most `times` times.
    'recycle' => [
        'after_days' => 7,
        'again_after_days' => 30,
        'times' => 2,
    ],

    // Days from the text before to each automatic follow-up (1st, 2nd, 3rd): day 3, day 7 and day 14 after the first text.
    'follow_up_gaps' => [1 => 3, 2 => 4, 3 => 7],

    // A customer whose product ran out this many days before their text is lapsed: they get the first text with promos
    // and only lapsed_follow_ups automatic follow-ups.
    'lapsed_days' => 30,
    'lapsed_follow_ups' => 1,

    // Held back to measure what the texts bring in: this percent of customers (the same customers every day) get no list
    // text between these days (Manila); AI Performance compares their orders with the texted customers'.
    'holdout' => [
        'percent' => (int) env('SMS_HOLDOUT_PERCENT', 10),
        'from' => env('SMS_HOLDOUT_FROM', '2026-12-09'),
        'until' => env('SMS_HOLDOUT_UNTIL', '2026-12-30'),
    ],

    // The promo message the AI follow-up agent sends when a customer says yes (a CRA's own text replaces it on SMS
    // Templates); {promos} becomes her numbered promos in effect for the customer's product.
    'promo_body' => "Hi {first_name}! Salamat po sa reply. Promo po namin ngayon sa {product}:\n{promos}\nReply lang po ng number ng gusto ninyo. - {cra_name}",

    // Used when no template fits.
    'default_body' => 'Hi {first_name}! Malapit na maubos ang {product} mo (~{run_out_date}). Reply YES para ma-reserve ang restock mo, o tatawagan ka ni {cra_name}.',

    // Sent instead of any reminder template when the customer's product already ran out before the text goes out (the
    // tracker lists run about a month behind, and leftovers even more): no date, no "malapit na maubos". Settings → SMS
    // Reminders can change it.
    'overdue_body' => 'Hi {first_name}! Kumusta po ang {product} mo? Matagal-tagal na po mula nung huli niyong order, baka ubos na po. Gusto niyo po bang mag-restock? Reply YES para ma-reserve, o tatawagan ka ni {cra_name}.',

    // A new "first text with promos" template starts from this (first-time buyers and lapsed customers).
    'first_time_body' => "Hi {first_name}! Paubos na po ba ang {product} ninyo? Promo po ngayon:\n{promos}\nReply ng number para ma-order. - {cra_name}",

    // A follow-up's text when the CRA has no follow-up template that fits.
    'follow_up_body' => 'Hi {first_name}, kumusta po ang {product} mo? Kung paubos na, pwede po namin i-reserve ang next order mo. Reply YES o tatawagan ka ni {cra_name}.',

    // The reserve text: sent on the day a reserved customer's order is to be processed (Reserve), asking them to reply YES.
    'reserve_body' => 'Hi {first_name}! Nag-pa-reserve ka ng order sa {product} noong {reserved_on}. Reply YES para ma-process ng personal order assistant ang order mo at matawagan ka. Salamat! - {cra_name}',

    // Added to every text that doesn't already say it.
    // The built-in first text with promos: for a first-time or lapsed customer (ran out lapsed_days or more ago) when
    // their CRA has no "First text with promos" of her own but has promos in effect for the product. {promos} lists
    // them all, numbered; the AI takes the number they reply. Settings → SMS Reminders can change it.
    'first_promo_body' => "Hi {first_name}! Kumusta po ang {product} nyo? Baka paubos na po. Promo po ngayon:\n{promos}\nReply lang po ng number ng gusto nyo. - {cra_name}",

    'opt_out_line' => 'Reply STOP to opt out.',

    // Replies (whole message, any case) that mean the customer wants to reorder, or never wants a text again.
    'yes_words' => ['YES', 'OO', 'Y', 'OPO', 'SIGE'],
    'stop_words' => ['STOP', 'HINTO', 'AYAW', 'UNSUBSCRIBE'],

    // Sent once when a customer replies STOP.
    'stop_confirmation' => 'Noted, {first_name}. Hindi ka na makakatanggap ng reminders mula sa amin.',

];
