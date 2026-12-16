<?php

namespace App\Services;

use App\Models\CustomerLink;
use App\Models\DoNotText;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiFlow;
use App\Models\SmsReply;
use App\Models\SmsReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reserve: a customer who will order on a later day. Reserving stops their automatic follow-ups, answers their open
 * replies, sets their lead's Repeat Purchase to Reserve and schedules the reserve text for the day picked (it asks them to
 * reply YES). They wait in Ready to order (Reserved · upcoming, then Process today on the day) until they order, the CRA
 * marks them Not interested or cancels it. No reply to the reserve text: the nightly follow-up check counts the next
 * follow-up from that day, as from any text.
 */
class SmsReservations
{
    /** Days ahead a reservation can be for. */
    public const MAX_DAYS = 30;

    /**
     * Reserve the customer's order for $day, or move their open reservation to it.
     */
    public function reserve(string $phoneKey, CarbonImmutable $day, ?string $note, User $by): SmsReservation
    {
        $latest = RestockReminder::where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        $label = 'Reserved for '.$day->format('M j');

        return DB::transaction(function () use ($phoneKey, $day, $note, $by, $latest, $label) {
            $reservation = SmsReservation::open()->where('phone_key', $phoneKey)->latest('id')->first();
            $isNew = $reservation === null;
            $reservation ??= new SmsReservation(['phone_key' => $phoneKey, 'user_id' => $latest->user_id, 'reserved_by' => $by->id]);
            $reservation->fill(['process_on' => $day->toDateString(), 'note' => filled($note) ? trim($note) : null])->save();

            // Their automatic follow-ups (and a reserve text for another day, or a text on the day itself) wait for the reserve day.
            $this->unsent($phoneKey)->where(fn (Builder $q) => $q->whereNull('scheduled_by')->orWhere('sms_reservation_id', $reservation->id)
                ->orWhereDate('remind_on', $day->toDateString()))
                ->update(['status' => RestockReminder::SKIPPED, 'error' => $label, 'queued_at' => null]);

            if (! DoNotText::has($phoneKey)) {
                RestockReminder::create([
                    ...$latest->only(['phone_key', 'phone_number', 'customer_name', 'product_id', 'products', 'covers', 'customer_type', 'run_out_on', 'user_id']),
                    'remind_on' => $day->toDateString(),
                    'kind' => RestockReminder::FOLLOW_UP,
                    'follow_up_number' => $latest->follow_up_number,
                    'scheduled_by' => $by->id,
                    'sms_reservation_id' => $reservation->id,
                    'note' => 'Reserve text',
                    'status' => RestockReminder::PENDING,
                ]);
            }
            RestockReminder::where('phone_key', $phoneKey)->noResponse()->update(['resolved_at' => now()]);

            if ($isNew) {
                SmsReply::where('phone_key', $phoneKey)->needsAnswer()->update(['handled_at' => now(), 'handled_by' => $by->id, 'action' => $label]);
                SmsAiFlow::where('phone_key', $phoneKey)->whereIn('stage', SmsAiFlow::OPEN)->update(['stage' => SmsAiFlow::DONE]);
                $this->markLeadReserved($phoneKey, $latest->user_id);
            }

            return $reservation;
        });
    }

    /**
     * The reserve text this customer would get, as if reserved today: shown in the Reserve form.
     */
    public function previewFor(RestockReminder $latest): string
    {
        $reminders = app(RestockReminders::class);
        $probe = $latest->replicate();
        $probe->sms_reservation_id = 0;
        $body = $reminders->templateFor($probe)?->body ?? config('sms_reminders.reserve_body');
        $today = CarbonImmutable::now(config('segmentation.timezone'))->format('M j');

        return $reminders->fill(str_replace('{reserved_on}', $today, $body), $latest, $latest->cra);
    }

    /**
     * The quick picks of the Reserve form: label => [day (Y-m-d), hint], from tomorrow up to MAX_DAYS ahead.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function quickPicks(): array
    {
        $today = CarbonImmutable::now(config('segmentation.timezone'))->startOfDay();
        $tomorrow = $today->addDay();
        $friday = $today->next(CarbonImmutable::FRIDAY);
        $monday = $today->next(CarbonImmutable::MONDAY);
        $months = [$today->day(1), $today->day(1)->addMonth()];
        $payday = collect([15, 30])->flatMap(fn (int $day) => array_map(fn (CarbonImmutable $month) => $month->day(min($day, $month->daysInMonth)), $months))
            ->filter(fn (CarbonImmutable $day) => $day->gt($today))->sort()->first();

        return collect([
            'Tomorrow' => $tomorrow,
            'Friday' => $friday->isSameDay($tomorrow) ? $friday->addWeek() : $friday,
            'Next week' => $monday,
            'Payday' => $payday,
        ])->filter(fn (?CarbonImmutable $day) => $day && $day->lte($today->addDays(self::MAX_DAYS)))
            ->map(fn (CarbonImmutable $day) => [$day->toDateString(), $day->format('D, M j')])->all();
    }

    /**
     * Close the reservation (cancelled, or not interested on the call): its reserve text, if not sent yet, is skipped.
     */
    public function close(SmsReservation $reservation, string $reason): void
    {
        $reservation->update(['closed_at' => now(), 'closed_reason' => $reason]);
        $this->unsent($reservation->phone_key)->where('sms_reservation_id', $reservation->id)
            ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Reservation: '.strtolower($reason), 'queued_at' => null]);
    }

    /**
     * Open reservations of the customers $forCra narrows to, leaving out those who ordered since they were reserved (a
     * Pancake order, or marked reordered), latest per customer.
     *
     * @param  callable(Builder): Builder  $forCra
     * @return Collection<string, SmsReservation> phone key => reservation
     */
    public function open(callable $forCra): Collection
    {
        $open = $forCra(SmsReservation::open())->orderBy('id')->get()->keyBy('phone_key');
        if ($open->isEmpty()) {
            return $open;
        }

        $ordered = $this->orderedSince($open);

        return $open->reject(fn (SmsReservation $reservation) => isset($ordered[$reservation->phone_key]));
    }

    /**
     * Open reservations of the CRA's customers due today or earlier (not ordered yet), soonest first: the reminder.
     *
     * @return Collection<string, SmsReservation>
     */
    public function dueFor(int $craId): Collection
    {
        $today = CarbonImmutable::now(config('segmentation.timezone'))->toDateString();

        return $this->open(fn (Builder $query) => $query->where('user_id', $craId)->whereDate('process_on', '<=', $today))
            ->sortBy(fn (SmsReservation $reservation) => $reservation->process_on->toDateString());
    }

    /**
     * The CRA's reserved orders to process today (or late): how many, and up to three "Name · products" lines for the
     * reminder pop-up.
     *
     * @return array{count: int, lines: list<string>}
     */
    public function dueSummary(int $craId): array
    {
        $due = $this->dueFor($craId);
        $keys = $due->keys()->take(3)->all();
        $latest = RestockReminder::whereIn('phone_key', $keys)->orderByDesc('remind_on')->orderByDesc('id')
            ->get(['phone_key', 'customer_name', 'products'])->unique('phone_key')->keyBy('phone_key');

        return [
            'count' => $due->count(),
            'lines' => collect($keys)->map(fn (string $key) => trim(($latest[$key]?->customer_name ?: $key).' · '.$latest[$key]?->products, ' ·'))->values()->all(),
        ];
    }

    /**
     * Close the open reservations of customers who ordered since (nightly): they're done.
     *
     * @return int reservations closed
     */
    public function closeOrdered(): int
    {
        $open = SmsReservation::open()->get();
        $ordered = $this->orderedSince($open);
        $ids = $open->filter(fn (SmsReservation $reservation) => isset($ordered[$reservation->phone_key]))->modelKeys();

        return $ids === [] ? 0 : SmsReservation::whereIn('id', $ids)->update(['closed_at' => now(), 'closed_reason' => SmsReservation::ORDERED]);
    }

    /**
     * Which of these reservations' customers ordered since they were reserved: a Pancake order (not canceled) on or after
     * the day reserved, or marked reordered after it.
     *
     * @param  Collection<int|string, SmsReservation>  $reservations
     * @return array<string, true> phone key => true
     */
    private function orderedSince(Collection $reservations): array
    {
        $tz = config('segmentation.timezone');
        $ordered = [];
        foreach ($reservations->chunk(1000) as $chunk) {
            $keys = $chunk->pluck('phone_key')->unique()->values()->all();
            $byKey = $chunk->keyBy('phone_key');
            $orderedOn = PancakeOrder::counted()->whereIn('phone_key', $keys)->selectRaw('phone_key, max(ordered_on) as last_on')->groupBy('phone_key')->pluck('last_on', 'phone_key');
            $marked = RestockReminder::whereIn('phone_key', $keys)->whereNotNull('reordered_at')->selectRaw('phone_key, max(reordered_at) as at')->groupBy('phone_key')->pluck('at', 'phone_key');

            foreach ($byKey as $key => $reservation) {
                $since = $reservation->created_at;
                if ((isset($orderedOn[$key]) && substr((string) $orderedOn[$key], 0, 10) >= $since->timezone($tz)->toDateString())
                    || (isset($marked[$key]) && (string) $marked[$key] >= $since->utc()->toDateTimeString())) {
                    $ordered[(string) $key] = true;
                }
            }
        }

        return $ordered;
    }

    /**
     * The customer's texts not sent or handed to the phone yet.
     */
    private function unsent(string $phoneKey): Builder
    {
        return RestockReminder::where('phone_key', $phoneKey)->followUpsToSend()->whereNull('handed_at');
    }

    /**
     * Their latest lead with the CRA (any of their numbers) gets Repeat Purchase = Reserve, unless it already has one, so
     * the CVR Tracker's Reserved count and Segmentation's Reserved list include them.
     */
    private function markLeadReserved(string $phoneKey, ?int $craId): void
    {
        $reserve = Lead::reserveRepeatPurchases()[0] ?? null;
        if (! $reserve || ! $craId) {
            return;
        }

        $formats = collect(CustomerLink::membersOf(CustomerLink::primaryFor($phoneKey)))->push($phoneKey)->unique()
            ->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
        $lead = Lead::whereIn('phone_number', $formats)->where('assigned_to', $craId)->orderByDesc('listed_on')->orderByDesc('id')->first();

        if ($lead && $lead->repeat_purchase === null) {
            $lead->forceFill(['repeat_purchase' => $reserve])->save();
        }
    }
}
