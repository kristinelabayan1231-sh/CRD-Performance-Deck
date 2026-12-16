{{-- Reserve's form (in its dialog: sms-reminders._reserve, or the tracker panel's, loaded by SmsReservationController::form).
     Needs: $latest, $reservation, $dialogId, $picked, $reserveOpen. --}}
@php($today = \App\Support\WorkingDate::realToday())
<form method="POST" action="{{ route('sms-reminders.reservations.store', $latest->phone_key) }}">
    @csrf
    <input type="hidden" name="reserve_form" value="{{ $dialogId }}">
    <input type="hidden" name="cra" value="{{ request('cra') }}">
    <header class="flex items-start gap-3 border-b border-line px-5 py-4">
        <div class="flex-1">
            <h2 id="{{ $dialogId }}-title" class="text-base font-semibold">Reserve {{ $latest->firstName() ?: 'the customer' }}'s order</h2>
            <p class="text-sm text-muted">Their follow-ups wait for the day you pick. That morning the reserve text below goes out, and they move to the top of Ready to order.</p>
        </div>
        <button type="button" data-close-dialog aria-label="Close" class="text-xl leading-none text-muted hover:text-ink">×</button>
    </header>
    <div class="grid gap-4 px-5 py-4">
        @if ($reserveOpen)
            <p role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-3 py-2 text-sm text-coral-700">{{ $errors->first('day') ?: $errors->first('note') }}</p>
        @endif
        <fieldset class="grid gap-2">
            <legend class="mb-2 text-xs font-semibold text-muted">Process the order on</legend>
            <div class="flex flex-wrap gap-1.5">
                @foreach (\App\Services\SmsReservations::quickPicks() as $quickLabel => [$quickDay, $quickHint])
                    <button type="button" data-reserve-pick="{{ $quickDay }}" aria-pressed="{{ $picked === $quickDay ? 'true' : 'false' }}"
                            class="flex h-9 items-center gap-1.5 rounded-full border border-line px-3 text-xs font-semibold hover:border-ink aria-pressed:border-ink aria-pressed:bg-ink aria-pressed:text-white">{{ $quickLabel }} <span class="font-normal opacity-70">{{ $quickHint }}</span></button>
                @endforeach
            </div>
            <label class="flex items-center gap-2 text-sm">Or pick a day
                <input type="date" name="day" data-reserve-day-input required value="{{ $picked }}" min="{{ $today->addDay()->toDateString() }}" max="{{ $today->addDays(\App\Services\SmsReservations::MAX_DAYS)->toDateString() }}"
                       class="h-9 rounded-lg border border-line px-2 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">
            </label>
            <p class="text-[0.6875rem] text-muted">From tomorrow, up to {{ \App\Services\SmsReservations::MAX_DAYS }} days ahead. Ordering today? Mark them ready to order instead.</p>
        </fieldset>
        <label class="grid gap-1.5">
            <span class="text-xs font-semibold text-muted">Note <span class="font-normal">(optional, shows on Ready to order)</span></span>
            <textarea name="note" rows="2" maxlength="200" placeholder="e.g. after sahod, 2 boxes, COD" class="w-full resize-y rounded-lg border border-line px-3 py-2 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('note', $reservation?->note) }}</textarea>
        </label>
        <div class="grid gap-1.5">
            <span class="text-xs font-semibold text-muted">Text on <span data-reserve-day>{{ $picked ? \Carbon\CarbonImmutable::parse($picked)->format('D, M j') : 'the day you pick' }}</span>, from {{ $latest->cra?->displayName() ?? 'their CRA' }}'s phone</span>
            <div class="rounded-2xl rounded-br-sm bg-[#e4e4e1] px-3 py-2 text-sm text-ink">{{ app(\App\Services\SmsReservations::class)->previewFor($latest) }}</div>
            <p class="text-[0.6875rem] text-muted">YES puts them in Ready to order for your call. No reply: their next follow-up goes out as usual, counted from that day. Edit the words in Templates (Reserve).</p>
        </div>
    </div>
    <footer class="flex justify-end gap-2 border-t border-line px-5 py-3">
        <button type="button" data-close-dialog class="h-9 rounded-lg border border-line px-3.5 text-sm font-semibold hover:border-ink">Cancel</button>
        <button type="submit" class="h-9 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-[#2a2a2a]">{{ $reservation ? 'Save new day' : 'Reserve' }}</button>
    </footer>
</form>
