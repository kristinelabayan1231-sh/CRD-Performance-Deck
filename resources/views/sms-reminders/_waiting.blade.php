{{-- Hand-overs nobody can miss (HandOverClock): customers waiting on their CRA, timed in minutes of her shift. A red
     panel once any is overdue: how many wait, Open oldest, and for supervisors the overdue ones (first three, the rest
     behind Show all) with their text, how long they waited, Open chat and Remind CRA. Nothing shows when nobody is
     waiting. Needs $clocks (HandOverClock::waiting keyed by phone_key). --}}
@php
    $waitViewAll = auth()->user()->can('sms_reminders.view_all');
    $waitLate = $clocks->filter(fn (array $row) => \App\Services\HandOverClock::state($row['minutes']) === 'late')->values();
    $waitOldest = $clocks->first();
    $waitOpen = fn (array $row) => $row['yes']
        ? route('sms-reminders.ready.index', array_filter(['phone' => $row['phone_key'], 'cra' => $waitViewAll ? $row['cra']?->id : null]))
        : route('sms-reminders.conversations.index', array_filter(['phone' => $row['phone_key'], 'cra' => $waitViewAll ? $row['cra']?->id : null, 'filter' => 'needs']));
    $waitButton = 'inline-flex h-[34px] items-center rounded-[10px] px-3.5 text-[0.8125rem] font-semibold';
    $initialsOf = fn (?string $name) => collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: '?';
    // How long: orange under a day of shift time, red from a day, dark red from two.
    $waitTone = fn (int $minutes) => match (true) {
        $minutes >= 48 * 60 => 'bg-[#7f1d1d] text-white',
        $minutes >= 24 * 60 => 'bg-[#dc2626] text-white',
        default => 'bg-[#ffedd5] text-[#9a3412]',
    };
    $late = $waitLate->isNotEmpty();
@endphp
@if ($waitOldest)
    <section aria-label="Customers waiting" @class(['overflow-hidden rounded-2xl border bg-white', 'border-[#fecaca]' => $late, 'border-line' => ! $late])>
        <div @class(['flex flex-wrap items-center gap-x-4 gap-y-3 px-[18px] py-3.5', 'bg-[#fff5f4]' => $late])>
            <span @class(['grid size-10 shrink-0 place-items-center rounded-xl', 'bg-[#dc2626]' => $late, 'bg-[#fff4cc]' => ! $late])>
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="{{ $late ? '#fff' : '#8a6100' }}" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            </span>
            <div class="min-w-0 flex-[1_1_300px]">
                <p @class(['text-[0.9375rem] font-extrabold', 'text-[#7f1d1d]' => $late])>{{ $clocks->count() }} {{ \Illuminate\Support\Str::plural('customer', $clocks->count()) }} waiting {{ $waitViewAll ? 'for an answer' : 'on you' }}</p>
                <p @class(['text-xs', 'text-[#7f1d1d]' => $late, 'text-muted' => ! $late])>
                    Oldest {{ \App\Services\HandOverClock::label($waitOldest['minutes']) }} of the shift
                    @if ($late)
                        · <strong>{{ $waitLate->count() }} overdue</strong>{{ $waitViewAll ? '' : ', your supervisor sees '.($waitLate->count() === 1 ? 'it' : 'them') }}
                    @endif
                </p>
            </div>
            <a href="{{ $waitOpen($waitOldest) }}" class="{{ $waitButton }} h-[38px] bg-ink text-white hover:bg-black">Open oldest</a>
        </div>
        @if ($waitViewAll && $late)
            @foreach ([$waitLate->take(3), $waitLate->slice(3)] as $part => $rows)
                @continue($rows->isEmpty())
                @if ($part === 1)
                    <details class="group">
                        <summary class="cursor-pointer list-none border-t border-[#f1e3e0] px-[18px] py-2.5 text-[0.8125rem] font-bold text-[#991b1b] [&::-webkit-details-marker]:hidden">
                            <span class="group-open:hidden">Show all {{ $waitLate->count() }} waiting</span><span class="hidden group-open:inline">Show fewer</span>
                        </summary>
                @endif
                <ul>
                    @foreach ($rows as $row)
                        <li class="grid grid-cols-[40px_minmax(0,1fr)] items-center gap-x-3.5 gap-y-1 border-t border-[#f1e3e0] px-[18px] py-3 sm:grid-cols-[40px_minmax(0,1fr)_auto]">
                            <span class="grid size-10 place-items-center rounded-full bg-[#fee2e2] text-xs font-extrabold text-[#991b1b]" aria-hidden="true">{{ $initialsOf($row['name']) }}</span>
                            <div class="min-w-0">
                                <p class="text-sm font-bold">{{ $row['name'] }} <span class="text-xs font-medium text-muted">· {{ $row['cra']?->displayName() ?? 'No CRA' }}</span></p>
                                <p class="mt-[3px] inline-block max-w-full truncate rounded-[10px_10px_10px_3px] bg-[#f4f4f3] px-2.5 py-1 text-[0.8125rem] text-[#3f3f3b]">“{{ \Illuminate\Support\Str::limit($row['text'], 80) }}”</p>
                            </div>
                            <div class="col-span-2 flex flex-wrap items-center justify-end gap-2 sm:col-span-1">
                                <span class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-[5px] text-xs font-bold whitespace-nowrap {{ $waitTone($row['minutes']) }}" title="Waiting {{ \App\Services\HandOverClock::label($row['minutes']) }} of the CRA's shift">
                                    <svg class="size-[13px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>Waiting {{ \App\Services\HandOverClock::label($row['minutes']) }}</span>
                                @if ($row['reminded'])
                                    <span class="text-xs font-semibold text-muted">Reminded</span>
                                @endif
                                <a href="{{ $waitOpen($row) }}" class="{{ $waitButton }} bg-ink text-white hover:bg-black">Open chat</a>
                                <form method="POST" action="{{ route('sms-reminders.conversations.remind', $row['phone_key']) }}">
                                    @csrf
                                    <button type="submit" class="{{ $waitButton }} border border-[#d9d9d6] bg-white text-ink hover:border-ink">Remind CRA</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($part === 1)
                    </details>
                @endif
            @endforeach
        @endif
    </section>
@endif
