{{-- Reserve: the button (Reserve, or Reserved · day once reserved) and its form: the day to process the order (from
     tomorrow, up to 30 days ahead; quick picks), an optional note and the reserve text that goes out that day.
     Needs: $latest (the customer's latest text); optional $reservation (their open one), $variant (header: Conversations,
     card: Ready to order's Change day) and $idSuffix. The tracker's customer panel has its own button (segmentation._spiels-panel). --}}
@php
    $reservation ??= \App\Models\SmsReservation::open()->where('phone_key', $latest->phone_key)->latest('id')->first();
    $variant ??= 'header';
    $dialogId = 'reserve-dialog-'.($idSuffix ?? $variant);
    $calendar = '<svg class="size-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>';
    $reserveOpen = ($errors->has('day') || $errors->has('note')) && old('reserve_form') === $dialogId;
    $picked = old('day', $reservation?->process_on->toDateString());
@endphp

@if ($variant === 'card')
    <button type="button" data-open-reserve="{{ $dialogId }}" class="h-8 rounded-lg border border-ink/15 bg-white/60 px-3 text-xs font-semibold hover:bg-white">Change day</button>
@else
    <button type="button" data-open-reserve="{{ $dialogId }}"
            title="{{ $reservation ? 'Change the day' : 'They\'ll order on a later day: pick the day, and they wait in Ready to order' }}"
            @class(['flex h-9 items-center gap-1.5 rounded-full px-3.5 text-xs font-semibold',
                'bg-ink text-white' => $reservation, 'border border-[#d9d9d6] bg-white text-ink hover:border-ink' => ! $reservation])>{!! $calendar !!}{{ $reservation ? 'Reserved · '.$reservation->process_on->format('M j') : 'Reserve' }}</button>
@endif

<dialog id="{{ $dialogId }}" data-reserve-dialog @if ($reserveOpen) data-open-now @endif aria-labelledby="{{ $dialogId }}-title" class="m-auto w-[min(30rem,calc(100vw-2rem))] rounded-2xl border border-line bg-white p-0 text-left text-ink shadow-xl backdrop:bg-ink/45">
    @include('sms-reminders._reserve-form')
</dialog>
