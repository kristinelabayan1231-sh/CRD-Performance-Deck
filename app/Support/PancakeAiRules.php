<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * Pancake Chats → Settings → Rules for the AI agent, saved as one Setting. The AI agent isn't connected yet; it will
 * read these. Interest words make it answer, vague messages get no reply, it takes an order only after
 * /FINALORDERREQUEST and a YES, each flow step sends one of our "/" shortcuts.
 */
class PancakeAiRules
{
    public const KEY = 'pancake_chats.ai_rules';

    /** Flow steps: key → [when, what it does]. The shortcut each sends is in the rules. */
    public const FLOW = [
        'interest' => ['Customer shows interest', 'Asks for the promo or price'],
        'yes_offer' => ['Customer says yes to the offer', 'Filled from the chat and the last waybill, then "Pa reply po ng YES". Not an order yet'],
        'details' => ['Customer sends or fixes details', 'Asks for a 2nd number (a housemate or relative) in case the first can\'t be reached'],
        'second_number' => ['Second number received', 'Checks the details and asks about the free consultation call'],
        'answers' => ['Customer answers', 'Asks for the YES to process the order'],
        'confirm' => ['YES after the order request', 'Order taken: goes to Ready to order, 2nd number added to the address'],
        'buyer_type' => ['₱5,000+ spent, no buyer tag', 'Asked once: personal use or reseller. Saves the Pancake tag'],
    ];

    public const HOURS = ['24/7' => '24/7', '6-22' => '6 AM – 10 PM'];

    /**
     * @return array{interest_words: list<string>, vague_words: list<string>, ask_second_number: bool, check_waybill: bool, flow: array<string, string>, buyer_type_ask: bool, buyer_type_min: int, hours: string, daily_limit: int}
     */
    public static function defaults(): array
    {
        return [
            'interest_words' => ['hm', 'how much', 'magkano', 'mgkano', 'promo', 'order', 'reorder', 'pabili'],
            'vague_words' => ['Get started', '👍 / stickers', 'ok', 'hi / hello alone', 'seen only'],
            'ask_second_number' => true,
            'check_waybill' => true,
            'flow' => ['interest' => 'repeatoffer', 'yes_offer' => 'finalorderrequest', 'details' => 'secondnumber', 'second_number' => 'checkdetails',
                'answers' => 'yestoprocess', 'confirm' => 'confirm', 'buyer_type' => 'buyertype'],
            'buyer_type_ask' => true,
            'buyer_type_min' => 5000,
            'hours' => '24/7',
            'daily_limit' => 100,
        ];
    }

    /**
     * @return array{interest_words: list<string>, vague_words: list<string>, ask_second_number: bool, check_waybill: bool, flow: array<string, string>, buyer_type_ask: bool, buyer_type_min: int, hours: string, daily_limit: int}
     */
    public static function get(): array
    {
        $saved = json_decode((string) Setting::value(self::KEY, ''), true);
        $defaults = self::defaults();

        if (! is_array($saved)) {
            return $defaults;
        }

        $rules = array_replace($defaults, array_intersect_key($saved, $defaults));
        $rules['flow'] = array_replace($defaults['flow'], array_intersect_key((array) $rules['flow'], $defaults['flow']));

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public static function save(array $rules, User $by): void
    {
        Setting::put(self::KEY, json_encode(array_intersect_key($rules, self::defaults()), JSON_UNESCAPED_UNICODE), $by);
    }
}
