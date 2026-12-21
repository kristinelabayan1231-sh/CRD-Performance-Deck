<?php

namespace App\Support;

use App\Models\SmsReply;
use Carbon\CarbonImmutable;

/**
 * Reads a customer's reply to a restock text without AI: Taglish keyword rules worked out from the replies CRAs got.
 * Spellings are evened out first ("mayron" / "myron" / "meron", "hnd" / "d" / "hindi", "p" → "pa") and fillers dropped
 * ("po", "nga", "ma'am"), then the first rule that fits wins: STOP, wrong number, not interested, already ordered, still
 * has stock, later, wants to order (YES). Anything else needs the CRA's answer. A short question ("May stock pa?") or a
 * phrase asking about the shop ("meron pa ba kayo") is never read as the customer's own stock or order.
 */
class SmsReplyReader
{
    /** Days the next follow-up waits when the customer says later and gives no day. */
    public const LATER_DAYS = 7;

    /** The furthest a customer's own day can push a follow-up. */
    private const MAX_DAYS = 90;

    /** A question this short ("May stock pa?") asks the shop; it isn't about the customer's own stock. */
    private const SHORT_QUESTION_WORDS = 5;

    /** Spellings that mean the same word. */
    private const SPELLINGS = [
        'p' => 'pa', 'papo' => 'pa', 'n' => 'na', 'napo' => 'na', 'npo' => 'na',
        'botle' => 'bottle', 'botles' => 'bottles', 'bottel' => 'bottle', 'botol' => 'bottle',
        'hnd' => 'hindi', 'hinde' => 'hindi', 'indi' => 'hindi', 'di' => 'hindi', 'd' => 'hindi',
        'mayron' => 'meron', 'mayroon' => 'meron', 'myron' => 'meron', 'merun' => 'meron', 'mayrun' => 'meron', 'mron' => 'meron',
        'my' => 'may', 'aq' => 'ako', 'q' => 'ako', 'akung' => 'akong',
        'walapa' => 'wala pa', 'wla' => 'wala', 'wlang' => 'walang', 'pira' => 'pera',
        'nlang' => 'na lang', 'nalang' => 'na lang', 'plng' => 'pa lang', 'palang' => 'pa lang', 'lng' => 'lang',
        'stocks' => 'stock', 'txt' => 'text', 'tx' => 'text', 'ngayun' => 'ngayon',
        'nkabili' => 'nakabili', 'nakaorder' => 'naka order', 'nkaorder' => 'naka order', 'nagorder' => 'nag order',
        'yong' => 'yung', 'ung' => 'yung', 'kc' => 'kasi', 'nyo' => 'niyo', 'ayoko' => 'ayaw ko',
    ];

    /** Words that add nothing, dropped before reading. */
    private const FILLERS = ['po', 'poh', 'ho', 'nga', 'naman', 'nman', 'nmn', 'maam', 'mam', 'madam', 'sir', 'boss', 'ah', 'eh', 'hehe', 'haha'];

    /** Words that may stand next to a YES word in a reply that only says yes ("Yes po", "Opo sige"). */
    private const YES_COMPANIONS = ['ok', 'okay', 'go', 'na', 'please', 'pls', 'salamat', 'thanks', 'thank', 'you', 'ulit'];

    private const STOP = [
        '/\b(wag|huwag) (na )?(kayo |ka |niyo |mo )?(mag ?text|text|i ?text)/',
        // "stop" anywhere ("please stop", "ok stop", "paki stop na"), except "nag stop" / "na stop": they stopped taking it.
        '/(?<!nag |na )\bstop\b/',
        '/\bunsubscribe\b/',
    ];

    private const WRONG_NUMBER = [
        '/\bwrong (number|num|no|send|sent|person)\b/',
        '/\bsino (ito|to|kayo|sila|ka)\b/',
        '/\bhindi (ko |kita )?(kayo )?kilala\b/',
        '/\bhindi ako si\b/',
        '/\bnot me\b/',
    ];

    private const NOT_INTERESTED = [
        '/\bhindi na (ako |kami )?(oorder|o order|mag ?order|bibili|bumili|kukuha|uulit|umorder)\b/',
        '/\bayaw (ko )?na\b/',
        '/\b(wag|huwag) na\b(?! muna)/',
        '/\bnot interested\b/',
        '/\bno thanks?\b/',
        '/\b(walang|wala) (kwenta|kuwenta|epekto|bisa|silbi)\b/',
        '/\bhindi (totoo|toto|effective|epektibo|tumalab|umepekto|gumana)\b/',
        '/\bscam\w*\b/',
        '/\b(peke|manloloko)\b/',
        '/\bmay suki na\b/',
        '/\bsa iba na (ako )?(bumibili|kumukuha|nag ?oorder)\b/',
    ];

    private const ORDERED = [
        '/\b(nakabili|naka order|nakapag ?order|nag ?order|umorder|bumili|nakakuha|natanggap|nareceive|na receive|nadeliver|nadelever|nadeliber|na deliver|dumating|nakuha) na\b/',
        '/\bna ?order (ko |namin )?na\b/',
        '/\bmeron na\b/',
        '/\balready (ordered|bought|have|got|received)\b/',
    ];

    private const HAS_STOCK = [
        '/\bmeron (\w+ ){0,2}pa\b/',
        '/\bmay (stock|natira|laman|tira|isa|dalawa|tatlo|\d+)\b( \w+){0,2}( pa)?\b/',
        '/\b(marami|madami|matagal|mataga|malayo) pa\b/',
        '/\bhindi (ko )?pa (ko )?(\w+ )?(ubos|naubos|nauubos|maubos|nangalahati|nangangalahati|kalahati|nagagamit|nagamit|ginagamit|nabubuksan|nabuksan|binubuksan|tapos|natatapos|natapos)\b/',
        '/\bngayon pa lang (ko )?(\w+ )?(ginamit|genamit|gagamitin|nagamit|binuksan|ginagamit)\b/',
        '/\b(kakasimula|kasisimula|kakabukas|kabubukas|kakaumpisa)\b/',
        '/\b(text|chat|message|tawag) (na lang |lang |na )?(ako|kita|kayo) (kapag|pag|if|when)\b/',
        '/\bstill (have|got)\b/',
        '/\bnot (yet )?(used up|finished|empty)\b/',
    ];

    private const LATER = [
        '/\b(wag|huwag|hindi) (na )?muna\b/',
        '/\bwala (pa )?(akong |ako |ang |kong )?(pera|pambayad|pang bayad|budget|pambili|pang bili)\b/',
        '/\b(sahod|sweldo|suweldo|payday|pay day|katapusan)\b/',
        '/\b(next|susunod na|isang) (week|linggo|month|buwan)\b/',
        '/\b(sa susunod|saka na|sa ibang araw|next time|later|bukas|tomorrow|mamaya na)\b/',
        '/\bpass\b/',
        '/\bsa \d{1,2}\b/',
    ];

    private const WANTS_TO_ORDER = [
        '/\b(oorder|o order|mag ?order|mag oorder|kukuha|bibili) (ulit |uli |na )?(ako|kami)\b/',
        '/\bpa ?(order|reserve)\b/',
        '/\b(patawag|pa ?call|call me|tawagan (mo |niyo )?(na )?ako)\b/',
        '/\b(gusto|interested) (ko |ako )?(mag ?order|umorder|bumili|kumuha)\b/',
    ];

    /** A quantity of a product ("1 bottle only", "2 box po", "isang bote lang"): an order, unless they ask the price. */
    private const ORDER_QUANTITY = '/\b(\d{1,2}|isa|isang|dalawa|dalawang|tatlo|tatlong|apat|one|two|three|four) ?(bottles?|bote|botelya|box|boxes|kahon|packs?|pcs|pieces?|sachets?)\b/';

    private const QUANTITY_WORDS = ['isa' => 1, 'isang' => 1, 'one' => 1, 'dalawa' => 2, 'dalawang' => 2, 'two' => 2,
        'tatlo' => 3, 'tatlong' => 3, 'three' => 3, 'apat' => 4, 'four' => 4];

    private const PRICE_WORDS = '/\b(magkano|how much|price|presyo|halaga)\b/';

    /** Month names and their first letters in English and Filipino ("mayo", never "may": it's a Tagalog word). */
    private const MONTHS = [
        'jan' => 1, 'ene' => 1, 'feb' => 2, 'peb' => 2, 'mar' => 3, 'apr' => 4, 'abr' => 4, 'mayo' => 5, 'jun' => 6, 'hun' => 6,
        'jul' => 7, 'hul' => 7, 'aug' => 8, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'dec' => 12, 'dis' => 12,
    ];

    /**
     * What $body means and, for still has stock / later, the day to text them again: their own day; else for later 7 days
     * on, and for still has stock none (their follow-ups stay on schedule, or go by pieces_left: how many they have left).
     *
     * @return array{kind: string, follow_up_on: ?CarbonImmutable, pieces_left: ?int}
     */
    public static function read(string $body, CarbonImmutable $today): array
    {
        $kind = self::kindOf($body);
        $followUpOn = match ($kind) {
            SmsReply::HAS_STOCK => self::dayIn(self::normalize($body), $today),
            SmsReply::LATER => self::dayIn(self::normalize($body), $today) ?? $today->addDays(self::LATER_DAYS),
            default => null,
        };

        $left = $kind === SmsReply::HAS_STOCK && preg_match(self::ORDER_QUANTITY, self::normalize($body), $match)
            ? (self::QUANTITY_WORDS[$match[1]] ?? (int) $match[1])
            : null;

        return ['kind' => $kind, 'follow_up_on' => $followUpOn, 'pieces_left' => $left ?: null];
    }

    public static function kindOf(string $body): string
    {
        // A reply that is only a STOP or YES word ("STOP", "Yes!") as before.
        $whole = strtoupper(trim((string) preg_replace('/[^\p{L}\s]+/u', '', $body)));
        $stopWords = config('sms_reminders.stop_words');
        if (in_array($whole, $stopWords, true)) {
            return SmsReply::STOP;
        }

        $text = self::normalize($body);
        $words = explode(' ', trim($text));
        $yesWords = array_map('strtolower', config('sms_reminders.yes_words'));
        $isQuestion = str_contains($body, '?') && count($words) <= self::SHORT_QUESTION_WORDS;
        // "Wag na po, may 3 bottle pa ako": the "wag na" is because they still have stock, not a no for good.
        $no = self::matches($text, self::HAS_STOCK, true) ? (string) preg_replace('/\b(wag|huwag) na\b/', '', $text) : $text;

        return match (true) {
            in_array(strtoupper($words[0]), $stopWords, true) || self::matches($text, self::STOP) => SmsReply::STOP,
            self::matches($text, self::WRONG_NUMBER) => SmsReply::WRONG_NUMBER,
            self::matches($no, self::NOT_INTERESTED) => SmsReply::NOT_INTERESTED,
            $isQuestion => SmsReply::OTHER,
            self::matches($text, self::ORDERED, true) => SmsReply::ORDERED,
            self::matches($text, self::HAS_STOCK, true) => SmsReply::HAS_STOCK,
            self::matches($text, self::LATER) => SmsReply::LATER,
            array_intersect($words, $yesWords) !== [] && array_diff($words, $yesWords, self::YES_COMPANIONS) === [],
            self::matches($text, self::WANTS_TO_ORDER) => SmsReply::YES,
            preg_match(self::ORDER_QUANTITY, $text) === 1 && preg_match(self::PRICE_WORDS, $text) === 0 => SmsReply::YES,
            default => SmsReply::OTHER,
        };
    }

    /**
     * Lower case, letters and digits only, one spelling per word, fillers dropped; padded with spaces.
     */
    public static function normalize(string $body): string
    {
        $text = str_replace(["ma'am", 'ma’am'], 'maam', mb_strtolower($body));
        // "3botle", "2box": the number apart from the word.
        $text = (string) preg_replace('/(\d)(?=(bot|box|kahon|pack|pcs|piece|sachet))/u', '$1 ', $text);
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $word = self::SPELLINGS[$word] ?? $word;
            if (! in_array($word, self::FILLERS, true)) {
                $words[] = $word;
            }
        }

        return (string) preg_replace('/ may (roon|ron) /', ' meron ', ' '.implode(' ', $words).' ');
    }

    /**
     * Whether a rule fits. With $aboutThem, a phrase asking about the shop ("meron pa ba", "may stock pa kayo") doesn't.
     *
     * @param  list<string>  $patterns
     */
    private static function matches(string $text, array $patterns, bool $aboutThem = false): bool
    {
        foreach ($patterns as $pattern) {
            if (! preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $around = $match[0][0].substr($text, $match[0][1] + strlen($match[0][0]), 12);
            if (! $aboutThem || ! preg_match('/\b(ba|kayo|niyo)\b/', $around)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The day the customer named: tomorrow, next week or month, "sa 15", "Dec 15", payday (the next 15th or month end),
     * or none. Never before tomorrow nor more than 90 days ahead.
     */
    private static function dayIn(string $text, CarbonImmutable $today): ?CarbonImmutable
    {
        $months = implode('|', array_keys(self::MONTHS));
        $day = match (true) {
            (bool) preg_match('/\b(bukas|tomorrow)\b/', $text) => $today->addDay(),
            (bool) preg_match('/\b(next|susunod na|isang) (week|linggo)\b/', $text) => $today->addWeek(),
            (bool) preg_match('/\b(next|susunod na|isang) (month|buwan)\b/', $text) => $today->addMonthNoOverflow(),
            (bool) preg_match('/\b('.$months.')[a-z]* (\d{1,2})\b/', $text, $match) => self::nextDate(self::MONTHS[$match[1]], (int) $match[2], $today),
            (bool) preg_match('/\b(sa|on|by) (\d{1,2})\b/', $text, $match),
            (bool) preg_match('/\b(\d{1,2})(st|nd|rd|th)\b/', $text, $match) => self::nextDayOfMonth((int) ($match[2] ?? $match[1]), $today),
            (bool) preg_match('/\b(katapusan|end of the month|end of month)\b/', $text) => self::nextDayOfMonth(31, $today),
            (bool) preg_match('/\b(sahod|sweldo|suweldo|payday|pay day|pera|pambayad|budget|pambili)\b/', $text) => self::nextPayday($today),
            default => null,
        };

        return $day?->min($today->addDays(self::MAX_DAYS));
    }

    /**
     * The next $day of a month from tomorrow on (the 30th is the month's last day in February).
     */
    private static function nextDayOfMonth(int $day, CarbonImmutable $today): ?CarbonImmutable
    {
        if ($day < 1 || $day > 31) {
            return null;
        }

        $from = $today->addDay()->startOfDay();
        for ($ahead = 0; $ahead < 3; $ahead++) {
            $month = $from->startOfMonth()->addMonthsNoOverflow($ahead);
            $date = $month->setDay(min($day, $month->daysInMonth));
            if ($date->gte($from)) {
                return $date;
            }
        }

        return null;
    }

    /**
     * $month $day this year, or next year once it has passed.
     */
    private static function nextDate(int $month, int $day, CarbonImmutable $today): ?CarbonImmutable
    {
        if ($day < 1 || $day > 31) {
            return null;
        }

        $date = $today->setDate($today->year, $month, 1);
        $date = $date->setDay(min($day, $date->daysInMonth));

        return $date->gt($today) ? $date : $date->addYearNoOverflow();
    }

    /**
     * The next payday from tomorrow on: the 15th or the month's last day.
     */
    private static function nextPayday(CarbonImmutable $today): CarbonImmutable
    {
        return collect([self::nextDayOfMonth(15, $today), self::nextDayOfMonth(31, $today)])->filter()->min();
    }
}
