<?php

namespace App\Services;

use App\Models\DoNotText;
use App\Models\SmsAiFlow;
use App\Models\SmsAiTakeover;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\SmsSurvey;
use App\Models\User;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;

/**
 * The feedback survey. A reply that's feedback on the product ("walang bisa product nyo") gets no answer on the day; it
 * waits for Sunday, when no list texts go out. Then the CRA's phone sends questions 1–2 (rating 1–5, how long A–D),
 * and after their answer questions 3–5 (OO/HINDI), then a thank-you signed with her name in texts. OO to question 5
 * goes to her as To Call. Part of an answer missing is asked once; a reply with no answer in it goes to the AI as usual.
 */
class SmsSurveys
{
    private const YES = ['oo', 'opo', 'oho', 'yes', 'yup', 'yep', 'sige', 'meron', 'mayroon'];

    private const NO = ['hindi', 'hinde', 'indi', 'no', 'nope', 'wala', 'ayoko', 'di', 'hnd', 'hndi'];

    private const NUMBERS = ['isa' => 1, 'one' => 1, 'dalawa' => 2, 'two' => 2, 'tatlo' => 3, 'three' => 3, 'apat' => 4, 'four' => 4, 'lima' => 5, 'five' => 5];

    /** The three OO/HINDI answers of the second text and their question numbers, in order. */
    private const YES_NO_FIELDS = ['followed_use' => 3, 'noticed_change' => 4, 'wants_call' => 5];

    public function __construct(private SmsSender $sender, private RestockReminders $reminders) {}

    /**
     * Feedback came in: a survey waits for Sunday. One at a time per customer, and none within 30 days of the last.
     */
    public static function queue(SmsReply $reply): ?SmsSurvey
    {
        $reply->loadMissing('reminder');
        $text = $reply->reminder;
        $recent = SmsSurvey::where('phone_key', $reply->phone_key)
            ->where(fn ($query) => $query->open()->orWhere('created_at', '>=', now()->subDays(30)))->exists();

        if (! $text || $recent || DoNotText::has($reply->phone_key)) {
            return null;
        }

        return SmsSurvey::create(['phone_key' => $reply->phone_key, 'phone_number' => $reply->phone_number, 'user_id' => $text->user_id ?? $reply->user_id,
            'restock_reminder_id' => $text->id, 'product_id' => $text->product_id, 'sms_reply_id' => $reply->id, 'status' => SmsSurvey::WAITING]);
    }

    /**
     * They opted out: no survey goes out or goes on.
     */
    public static function cancelFor(string $phoneKey): void
    {
        SmsSurvey::where('phone_key', $phoneKey)->open()->update(['status' => SmsSurvey::CANCELLED]);
    }

    /**
     * Sunday run (every few minutes): each CRA's phone sends one waiting survey, oldest first, up to per_phone a Sunday.
     * Every run first closes surveys left unanswered for expires_days.
     *
     * @return int Surveys started
     */
    public function sendDue(?CarbonImmutable $now = null): int
    {
        $now ??= SmsSettings::now();
        $this->closeUnanswered();

        [$from, $until] = config('sms_ai.survey.hours');
        if (! $now->isSunday() || $now->format('H:i') < $from || $now->format('H:i') >= $until) {
            return 0;
        }

        $dayStart = $now->startOfDay()->setTimezone(config('app.timezone'));
        $craIds = SmsSurvey::where('status', SmsSurvey::WAITING)->whereNotNull('user_id')->distinct()->pluck('user_id');
        $started = 0;

        foreach (User::whereKey($craIds)->get() as $cra) {
            $sentToday = SmsSurvey::where('user_id', $cra->id)->where('first_sent_at', '>=', $dayStart)->count();
            if (! SmsAiSettings::worksFor($cra) || $sentToday >= (int) config('sms_ai.survey.per_phone')) {
                continue;
            }

            $survey = SmsSurvey::with('reminder')->where('user_id', $cra->id)->where('status', SmsSurvey::WAITING)->oldest('id')->first();
            if (! $survey->reminder || DoNotText::has($survey->phone_key)) {
                $survey->update(['status' => SmsSurvey::CANCELLED]);

                continue;
            }

            if ($this->text($cra, $survey, 'first')) {
                $survey->update(['status' => SmsSurvey::FIRST_SENT, 'first_sent_at' => now()]);
                $started++;
            }
        }

        return $started;
    }

    /**
     * Their reply to an open survey. False when it holds no answer at all (a question, an order): the AI answers it as usual.
     */
    public function answer(SmsReply $reply, SmsSurvey $survey): bool
    {
        $survey->loadMissing(['cra', 'reminder']);
        $cra = $survey->cra;

        if (! $cra || ! $survey->reminder) {
            return false;
        }

        $missing = $survey->status === SmsSurvey::FIRST_SENT
            ? $this->readFirst($survey, (string) $reply->body)
            : $this->readSecond($survey, (string) $reply->body);

        if ($missing === null) {
            return false;
        }

        if ($missing !== [] && ! $survey->asked_again) {
            $this->text($cra, $survey, 'ask_again', ['{questions}' => 'tanong '.collect($missing)->join(', ', ' at ')]);
            $survey->asked_again = true;
        } elseif ($survey->status === SmsSurvey::FIRST_SENT) {
            $this->text($cra, $survey, 'second');
            $survey->fill(['status' => SmsSurvey::SECOND_SENT, 'second_sent_at' => now(), 'asked_again' => false]);
        } else {
            $this->text($cra, $survey, $survey->wants_call ? 'thanks_call' : 'thanks');
            $survey->fill(['status' => SmsSurvey::DONE, 'answered_at' => now()]);
        }
        $survey->save();

        $wantsCall = $survey->status === SmsSurvey::DONE && $survey->wants_call;
        $reply->update(['kind' => SmsReply::OTHER, 'ai_category' => $wantsCall ? 'wants_call' : null, 'ai_read_at' => now(),
            'ai_summary' => 'Survey: '.$survey->answersLine(), 'handled_at' => $wantsCall ? null : now()]);

        // OO to question 5: To Call, the CRA's from here.
        if ($wantsCall) {
            SmsAiFlow::create(['phone_key' => $survey->phone_key, 'user_id' => $survey->user_id, 'restock_reminder_id' => $survey->restock_reminder_id,
                'product_id' => $survey->product_id, 'stage' => SmsAiFlow::HANDED_OVER, 'note' => 'To Call: asked for a call in the survey']);
            SmsAiTakeover::firstOrCreate(['phone_key' => $survey->phone_key], ['user_id' => null]);
        }

        return true;
    }

    /**
     * Questions 1 and 2: a rating 1–5 and A–D (or "2 weeks", "1 buwan"). Null when neither is in it.
     *
     * @return list<int>|null The questions still unanswered
     */
    private function readFirst(SmsSurvey $survey, string $body): ?array
    {
        $text = mb_strtolower($body);
        $weeks = null;

        if (preg_match('/(\d+|isang|isa|one|dalawang|two)\s*(weeks?|wks?|linggo)/u', $text, $match)) {
            $count = (int) $match[1] ?: (in_array($match[1], ['dalawang', 'two'], true) ? 2 : 1);
            $weeks = match (true) {
                $count <= 2 => 'B',
                $count <= 4 => 'C',
                default => 'D',
            };
        } elseif (preg_match('/(\d+\s*|isang\s*|one\s*)?(months?|buwan)/u', $text, $match)) {
            $weeks = 'D';
        } elseif (preg_match('/\d+\s*(days?|araw)|kakasimula|ngayon lang/u', $text, $match)) {
            $weeks = 'A';
        } elseif (preg_match('/(?<![a-z])[a-d](?![a-z])/u', $text, $match)) {
            $weeks = strtoupper($match[0]);
        }
        if ($weeks !== null) {
            $text = str_replace($match[0], ' ', $text);
        }

        $rating = null;
        if (preg_match('/(?<!\d)([1-5])(?!\d)/', $text, $match)) {
            $rating = (int) $match[1];
        } elseif (preg_match('/\b('.implode('|', array_keys(self::NUMBERS)).')\b/u', $text, $match)) {
            $rating = self::NUMBERS[$match[1]];
        }

        if ($rating === null && $weeks === null) {
            return null;
        }

        $survey->rating ??= $rating;
        $survey->weeks ??= $weeks;

        return array_values(array_filter([$survey->rating ? null : 1, $survey->weeks ? null : 2]));
    }

    /**
     * Questions 3 to 5: OO / HINDI in order, filling the unanswered ones. Null when none is in it.
     *
     * @return list<int>|null The questions still unanswered
     */
    private function readSecond(SmsSurvey $survey, string $body): ?array
    {
        preg_match_all('/\b('.implode('|', [...self::YES, ...self::NO]).')\b/u', mb_strtolower($body), $matches);
        $answers = array_map(fn (string $word) => in_array($word, self::YES, true), $matches[1]);

        if ($answers === []) {
            return null;
        }

        foreach (array_keys(self::YES_NO_FIELDS) as $field) {
            if ($survey->{$field} === null && $answers !== []) {
                $survey->{$field} = array_shift($answers);
            }
        }

        return array_values(array_filter(self::YES_NO_FIELDS, fn (int $question, string $field) => $survey->{$field} === null, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Sent and waiting longer than expires_days: closed, the answers so far kept.
     */
    private function closeUnanswered(): void
    {
        $before = now()->subDays((int) config('sms_ai.survey.expires_days'));
        SmsSurvey::where('status', SmsSurvey::FIRST_SENT)->where('first_sent_at', '<', $before)->update(['status' => SmsSurvey::NO_ANSWER]);
        SmsSurvey::where('status', SmsSurvey::SECOND_SENT)->where('second_sent_at', '<', $before)->update(['status' => SmsSurvey::NO_ANSWER]);
    }

    /**
     * Send one of the survey texts from the CRA's phone; saved in the chat as the AI's.
     *
     * @param  array<string, string>  $extra
     */
    private function text(User $cra, SmsSurvey $survey, string $key, array $extra = []): bool
    {
        $body = $this->reminders->fill(strtr((string) config('sms_ai.survey.texts.'.$key), $extra), $survey->reminder, $cra, false);

        if ($this->sender->send($cra, $survey->phone_number, $body) !== SmsSender::SENT) {
            return false;
        }

        SmsMessage::create(['restock_reminder_id' => $survey->restock_reminder_id, 'phone_user_id' => $cra->id, 'sent_by' => null,
            'phone_number' => $survey->phone_number, 'body' => $body, 'sent_at' => now(), 'is_ai' => true]);

        return true;
    }
}
