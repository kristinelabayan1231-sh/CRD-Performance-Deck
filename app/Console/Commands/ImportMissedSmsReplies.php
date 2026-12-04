<?php

namespace App\Console\Commands;

use App\Models\CustomerLink;
use App\Models\DoNotText;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\LeadGenerator;
use App\Services\SmsReplyFollowUps;
use App\Support\SmsReplyReader;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use XMLReader;

/**
 * Brings in the replies a CRA's phone got while its "Forward replies" macro was broken, from an SMS Backup & Restore
 * XML of the phone. Only texts from numbers the CRA's phone had texted (a sent restock text or a typed follow-up) before
 * the reply count; personal texts are left out. A reply already on the site (same number and text within minutes) or
 * delivered twice by the carrier is saved once. Each reply is read and changes follow-ups like a live one, but a day
 * the customer named that has passed becomes tomorrow, and nothing is texted: a STOP goes on the do-not-text list with
 * no late confirmation. Dry run unless --apply.
 */
class ImportMissedSmsReplies extends Command
{
    protected $signature = 'sms:import-missed-replies
        {file : SMS Backup & Restore XML from the CRA\'s phone}
        {cra : The CRA (user id) whose phone it is}
        {--since=2026-11-25 : First day (Y-m-d, Philippine time) of replies to bring in}
        {--apply : Save the replies; without it nothing is written}';

    protected $description = 'Bring in the replies a CRA\'s phone got while its Forward replies macro was broken, from an SMS backup';

    /** Minutes apart a backup reply and a saved one with the same text may be and still be the same reply. */
    private const SAME_REPLY_MINUTES = 10;

    private const TIMEZONE = 'Asia/Manila';

    public function handle(SmsReplyFollowUps $followUps): int
    {
        $cra = User::find($this->argument('cra'));
        $file = $this->argument('file');

        if (! $cra || ! is_readable($file)) {
            $this->error(! $cra ? 'No such CRA.' : 'Can\'t read the backup file.');

            return self::FAILURE;
        }

        $since = CarbonImmutable::parse($this->option('since'), self::TIMEZONE)->startOfDay();
        $received = $this->receivedTexts($file, $since);
        $counts = ['in backup' => $received->count(), 'not texted by this CRA' => 0, 'already on the site' => 0, 'to bring in' => 0];
        $kinds = [];

        foreach ($received as $text) {
            $phoneKey = CustomerLink::primaryFor(LeadGenerator::normalizePhone($text['number']));
            $reminder = $this->textedBefore($cra, $phoneKey, $text['at']);

            if (! $reminder) {
                $counts['not texted by this CRA']++;

                continue;
            }

            if ($this->alreadySaved($phoneKey, $text['body'], $text['at'])) {
                $counts['already on the site']++;

                continue;
            }

            ['kind' => $kind, 'follow_up_on' => $followUpOn] = SmsReplyReader::read($text['body'], CarbonImmutable::parse($text['at']->setTimezone(self::TIMEZONE)->toDateString()));
            $counts['to bring in']++;
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;

            if ($this->option('apply')) {
                $this->save($followUps, $cra, $reminder, $phoneKey, $text, $kind, $followUpOn);
            }
        }

        $this->table(['', 'Replies'], collect($counts)->map(fn (int $count, string $label) => [$label, $count])->values());
        $this->table(['Read as', 'Replies'], collect($kinds)->map(fn (int $count, string $kind) => [SmsReply::KINDS[$kind][0] ?? $kind, $count])->values());
        $this->info($this->option('apply') ? "Saved {$counts['to bring in']} replies." : 'Dry run: nothing saved. Run again with --apply to save.');

        return self::SUCCESS;
    }

    /**
     * The texts the phone received from $since on, oldest first, each once (the carrier sometimes delivers one twice).
     *
     * @return Collection<int, array{number: string, body: string, at: CarbonImmutable}>
     */
    private function receivedTexts(string $file, CarbonImmutable $since): Collection
    {
        $reader = new XMLReader;
        $reader->open($file, null, LIBXML_NONET);
        $texts = [];

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'sms' || $reader->getAttribute('type') !== '1') {
                continue;
            }

            $number = (string) $reader->getAttribute('address');
            $body = (string) $reader->getAttribute('body');
            $receivedMs = (int) $reader->getAttribute('date');
            $sentMs = (int) $reader->getAttribute('date_sent') ?: $receivedMs;
            $at = CarbonImmutable::createFromTimestampMs($sentMs)->utc();

            if ($at->lt($since) || trim($body) === '' || strlen(preg_replace('/\D+/', '', $number)) < 10) {
                continue;
            }

            $key = LeadGenerator::normalizePhone($number).'|'.mb_strtolower(trim($body)).'|'.intdiv($sentMs, 1000);
            $texts[$key] ??= ['number' => $number, 'body' => $body, 'at' => $at];
        }

        $reader->close();

        return collect($texts)->sortBy(fn (array $text) => $text['at']->getTimestamp())->values();
    }

    /**
     * The latest text $cra's list sent $phoneKey before $at (a restock text or a follow-up typed by hand), if any.
     */
    private function textedBefore(User $cra, string $phoneKey, CarbonImmutable $at): ?RestockReminder
    {
        return RestockReminder::where('phone_key', $phoneKey)->where('user_id', $cra->id)
            ->where(fn ($query) => $query->where(fn ($sent) => $sent->where('status', RestockReminder::SENT)->where('sent_at', '<=', $at))
                ->orWhereHas('manualMessages', fn ($typed) => $typed->where('sent_at', '<=', $at)))
            ->latest('id')->first();
    }

    private function alreadySaved(string $phoneKey, string $body, CarbonImmutable $at): bool
    {
        return SmsReply::where('phone_key', $phoneKey)
            ->whereBetween('received_at', [$at->subMinutes(self::SAME_REPLY_MINUTES), $at->addMinutes(self::SAME_REPLY_MINUTES)])
            ->get(['body'])->contains(fn (SmsReply $reply) => mb_strtolower(trim($reply->body)) === mb_strtolower(trim($body)));
    }

    /**
     * Save the reply as the live endpoint would, at the time it came in. No text is sent.
     *
     * @param  array{number: string, body: string, at: CarbonImmutable}  $text
     */
    private function save(SmsReplyFollowUps $followUps, User $cra, RestockReminder $reminder, string $phoneKey, array $text, string $kind, ?CarbonImmutable $followUpOn): void
    {
        $tomorrow = WorkingDate::realToday()->addDay();
        $reply = SmsReply::create([
            'user_id' => $cra->id,
            'restock_reminder_id' => $reminder->id,
            'phone_key' => $phoneKey,
            'phone_number' => $text['number'],
            'body' => $text['body'],
            'kind' => $kind,
            'follow_up_on' => $followUpOn?->max($tomorrow)->toDateString(),
            'received_at' => $text['at'],
        ]);
        $followUps->apply($reply);

        if ($kind === SmsReply::STOP && ! DoNotText::has($phoneKey)) {
            DoNotText::create(['phone_key' => $phoneKey, 'reason' => 'Replied '.strtoupper(trim($text['body']))]);
            RestockReminder::where('phone_key', $phoneKey)->changeable()
                ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Opted out']);
            $reply->update(['handled_at' => now()]);
        }
    }
}
