<?php

namespace App\Http\Controllers;

use App\Models\RestockReminder;
use App\Models\SmsReservation;
use App\Services\SmsReservations;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Reserve (Conversations, Ready to order and the Exclusive Lead Tracker's customer panel): the CRA picks the day the
 * customer's order is to be processed, from tomorrow up to SmsReservations::MAX_DAYS ahead, with an optional note; the
 * same form changes the day. Cancel reservation closes it. A CRA reserves her own customers; sms_reminders.view_all any.
 */
class SmsReservationController extends Controller
{
    public function store(Request $request, string $phoneKey, SmsReservations $reservations): RedirectResponse
    {
        $latest = RestockReminder::where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($latest->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);
        $today = WorkingDate::realToday();
        $data = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'after:'.$today->toDateString(), 'before_or_equal:'.$today->addDays(SmsReservations::MAX_DAYS)->toDateString()],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'day.after' => 'Pick a day from tomorrow. Ordering today? Mark them ready to order instead.',
            'day.before_or_equal' => 'Pick a day up to '.SmsReservations::MAX_DAYS.' days ahead.',
        ]);

        $day = CarbonImmutable::parse($data['day']);
        $moved = SmsReservation::open()->where('phone_key', $phoneKey)->exists();
        $reservations->reserve($phoneKey, $day, $data['note'] ?? null, $request->user());
        $name = $latest->customer_name ?: 'The customer';

        return back()->with('status', $moved
            ? "{$name}'s reservation moved to {$day->format('D, M j')}."
            : "{$name} is reserved for {$day->format('D, M j')}: now in Ready to order. The reserve text goes out that day.");
    }

    /**
     * The tracker's customer panel: its Reserve button's label and the form for its dialog.
     */
    public function form(Request $request, string $phoneKey): JsonResponse
    {
        $latest = RestockReminder::with('cra')->where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($latest->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);
        $reservation = SmsReservation::open()->where('phone_key', $phoneKey)->latest('id')->first();

        return response()->json([
            'label' => $reservation ? $reservation->process_on->format('M j') : 'Reserve',
            'reserved' => $reservation !== null,
            'html' => view('sms-reminders._reserve-form', [
                'latest' => $latest, 'reservation' => $reservation, 'dialogId' => 'panel-reserve-dialog',
                'picked' => $reservation?->process_on->toDateString(), 'reserveOpen' => false,
            ])->render(),
        ]);
    }

    public function destroy(Request $request, SmsReservation $smsReservation, SmsReservations $reservations): RedirectResponse
    {
        abort_unless($smsReservation->closed_at === null, 404);
        abort_unless($smsReservation->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);

        $reservations->close($smsReservation, SmsReservation::CANCELLED);
        $name = RestockReminder::where('phone_key', $smsReservation->phone_key)->latest('id')->value('customer_name') ?: 'The customer';

        return redirect()->route('sms-reminders.ready.index', array_filter(['cra' => $request->input('cra')]))
            ->with('status', "{$name}'s reservation is cancelled.");
    }
}
