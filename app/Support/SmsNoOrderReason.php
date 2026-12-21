<?php

namespace App\Support;

use App\Models\SmsReply;

/**
 * Why a customer who answered our text didn't reorder, for the Presentation Board's graph. A reply's own reason comes
 * first when a person sorted it (sms_replies.no_order_reason), then the reason the AI agent saved with it
 * (SmsDeclineReason), then keyword rules on the reply (as SmsReplyReader reads it). One reason per customer (ofCustomer).
 */
class SmsNoOrderReason
{
    public const STOCK = 'stock';

    public const NO_RESULTS = 'no_results';

    public const NOT_NEEDED = 'not_needed';

    public const BAD_ITEM = 'bad_item';

    public const LATER = 'later';

    public const NO_BUDGET = 'no_budget';

    public const SWITCHED = 'switched';

    /** Opted out without saying why. */
    public const OPTED_OUT = 'opted_out';

    /** Said no without saying why. */
    public const SAID_NO = 'said_no';

    /** The reply gives no reason and isn't a no (a question, "ok po"): the customer isn't in the graph. */
    public const NONE = 'none';

    /** Reason => label, in the graph's order when they tie. */
    public const LABELS = [
        self::STOCK => 'Still has stock',
        self::NO_RESULTS => 'No result from the product',
        self::NOT_NEEDED => 'Does not need it now',
        self::BAD_ITEM => 'Wrong, fake or damaged item',
        self::LATER => 'Will order later',
        self::NO_BUDGET => 'No budget now',
        self::SWITCHED => 'Uses another product or seller',
        self::OPTED_OUT => 'Opted out, gave no reason',
        self::SAID_NO => 'Said no, gave no reason',
    ];

    /** Reasons that are a complaint: a YES sorted as one was read wrong. */
    public const COMPLAINTS = [self::NO_RESULTS, self::BAD_ITEM];

    /** Weakest last: a customer who said why keeps that over a plain later, stop or no. */
    private const WEAK = [self::LATER, self::OPTED_OUT, self::SAID_NO];

    /** SmsDeclineReason category => reason; the others (other, no_answer, opted_out…) leave it to the rules. */
    private const FROM_AI = [
        'has_stock' => self::STOCK,
        'no_results' => self::NO_RESULTS,
        'side_effect' => self::NO_RESULTS,
        'price' => self::NO_BUDGET,
        'switched' => self::SWITCHED,
        'bought_elsewhere' => self::SWITCHED,
        'not_needed' => self::NOT_NEEDED,
        'changed_mind' => self::NOT_NEEDED,
        'later' => self::LATER,
    ];

    /** Rules on SmsReplyReader::normalize()'s text, first that fits wins. */
    private const RULES = [
        self::SWITCHED => [
            '/\bmay suki na\b/', '/\bsa iba na\b/', '/\bmeron na ako ginagamit\b/',
        ],
        self::NO_RESULTS => [
            '/\b(walang|wala|wla|wlang|walay) (\w+ )?(epekto|efecto|epicto|bisa|silbi|kwenta|kuwenta|talab|alibyo|improvement|panalo|\w*bago|pag ?ba?bago|pagbabago)\b/',
            '/\bno effects?\b/', '/\b(not|noy|hindi) (\w+ )?(effective|epek\w*|mabisa|tumalab|gumana|gumagana|gumagna|gumaling|mgaling|humiyang|umepekto|nawala|lumiliit|natanggal|nagbabago|legit)\b/',
            '/\b(lalo|lalong|mas) (lang |labo |ito |itong )?(lumala|lumabo|labo|umitim)\b/', '/\bganon (pa ?rin|parin)\b/',
            '/\b(puro|lagi|lage|lageng|laging|apart na) (\w+ )?talo\b/', '/\btalo (ako|na?man|yung|yng|pa)\b/', '/^ talo $/', '/\bhindi (pa )?(nga )?(ako )?nana(lo|nalo)\b/', '/\bnatata?lo\b/',
        ],
        self::BAD_ITEM => [
            '/\b(scam\w*|manloloko|pangilad|nagkalas\w*|sira|basag|expired)\b/',
            '/\b(mali|iba|wrong) (ang |yung |na )?(item|order|pinadala|binigay|hinatid|pinahatid)\b/',
            '/\b(fake|peke)\b/', '/\bwala laman\b/',
        ],
        self::STOCK => [
            '/\b(hindi ko|hindi|di ko|dipa|diko|dq|hindi kupa|hindi kopa) (pa )?(na )?(nagamit|nagagamit|naubos|naobos|ubos|gagamit|ngamit|nagaga)\b/',
            '/\b(dami|marami|marame|mrmi) pa\b/', '/\bmeron pa\b/', '/\bmay stock pa\b/', '/\bsupply pa\b/',
        ],
        self::NO_BUDGET => [
            '/\b(budget|financial|pambayad|pambili)\b/', '/\b(wala|walang|pag may|kapag may) (\w+ )?(pera|kwarta)\b/',
        ],
        self::NOT_NEEDED => [
            '/\b(not needed?|no need|no longer interested)\b/', '/\b(gumaling|magaling) na\b/',
            '/\bhindi (na |ko |ko pa |pa |kupa )?(na )?kailangan\b/', '/\bhindi (ako )?nag ?sasabong\b/',
        ],
        self::LATER => [
            '/\bnext ?time\b/', '/\bsa susunod\b/', '/\bhindi pa ako naka ?pag decide\b/',
        ],
    ];

    /**
     * The reason in one reply. $sorted = its no_order_reason, $aiReason = the SmsDeclineReason category saved with it.
     */
    public static function of(string $kind, string $body, ?string $sorted = null, ?string $aiReason = null): string
    {
        if ($sorted !== null) {
            return $sorted;
        }

        $fromAi = self::FROM_AI[$aiReason] ?? null;
        if ($fromAi !== null && ! in_array($fromAi, self::WEAK, true)) {
            return $fromAi;
        }
        // A complaint can be read as a YES ("di gumaling mata ko"); any other YES gives no reason.
        $rules = match (true) {
            $kind === SmsReply::YES => array_intersect_key(self::RULES, array_flip(self::COMPLAINTS)),
            in_array($kind, [SmsReply::ORDERED, SmsReply::WRONG_NUMBER], true) => [],
            // "Next time, meron pa": still has stock is why.
            $kind === SmsReply::HAS_STOCK => array_diff_key(self::RULES, [self::LATER => true]),
            default => self::RULES,
        };
        $text = SmsReplyReader::normalize($body);
        foreach ($rules as $reason => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $text)) {
                    return $reason;
                }
            }
        }

        return $fromAi ?? match ($kind) {
            SmsReply::HAS_STOCK => self::STOCK,
            SmsReply::LATER => self::LATER,
            SmsReply::STOP => self::OPTED_OUT,
            SmsReply::NOT_INTERESTED => self::SAID_NO,
            default => preg_match('/^ (no|hindi)( na| muna)* $/', $text) ? self::SAID_NO : self::NONE,
        };
    }

    /**
     * One customer's reason from their replies' (oldest first): the latest that says why, else later, opted out or no.
     *
     * @param  list<string>  $reasons
     * @return int|null the index of the reply that shows it; null when none gives a reason
     */
    public static function ofCustomer(array $reasons): ?int
    {
        $given = array_filter($reasons, fn (string $reason) => $reason !== self::NONE);
        $strong = array_diff($given, self::WEAK);
        if ($strong !== []) {
            return array_key_last($strong);
        }
        foreach (self::WEAK as $weak) {
            if (($at = array_keys($given, $weak, true)) !== []) {
                return end($at);
            }
        }

        return null;
    }
}
