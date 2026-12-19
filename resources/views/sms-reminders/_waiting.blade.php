{{-- Hand-overs nobody can miss (HandOverClock): customers waiting on their CRA, timed in minutes of her shift. A CRA
     sees "Waiting on you" with the oldest; supervisors see the team's, with Open and Remind CRA on the overdue ones.
     Nothing shows when nobody is waiting. Needs $clocks (HandOverClock::waiting keyed by phone_key). --}}
@php
    $waitViewAll = auth()->user()->can('sms_reminders.view_all');
    $waitLate = $clocks->filter(fn (array $row) => \App\Services\HandOverClock::state($row['minutes']) === 'late');
    $waitOldest = $clocks->first();
    $waitOpen = fn (array $row) => $row['yes']
        ? route('sms-reminders.ready.index', array_filter(['phone' => $row['phone_key'], 'cra' => $waitViewAll ? $row['cra']?->id : null]))
        : route('sms-reminders.conversations.index', array_filter(['phone' => $row['phone_key'], 'cra' => $waitViewAll ? $row['cra']?->id : null, 'filter' => 'needs']));
@endphp
@if ($waitOldest)
    <section aria-label="Customers waiting" @class([
        'overflow-hidden rounded-2xl border bg-white',
        'border-[#f3c9c2]' => $waitLate->isNotEmpty(),
        'border-line' => $waitLate->isEmpty(),
    ])>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
            @include('sms-reminders._clock', ['minutes' => $waitOldest['minutes']])
            <div class="min-w-60 flex-1">
                <p class="text-sm font-semibold">{{ $waitViewAll ? 'Team: customers waiting' : 'Waiting on you' }}</p>
                <p class="text-xs text-muted">
                    {{ $clocks->count() }} {{ \Illuminate\Support\Str::plural('customer', $clocks->count()) }} waiting
                    · oldest {{ \App\Services\HandOverClock::label($waitOldest['minutes']) }} of the shift
                    @if ($waitLate->isNotEmpty())
                        · <strong class="text-coral-700">{{ $waitLate->count() }} overdue</strong>{{ $waitViewAll ? '' : ', your supervisor sees '.($waitLate->count() === 1 ? 'it' : 'them') }}
                    @endif
                </p>
            </div>
            <a href="{{ $waitOpen($waitOldest) }}" class="inline-flex h-9 items-center rounded-full bg-ink px-4 text-sm font-semibold text-white hover:bg-ink/90">Open oldest</a>
        </div>
        @if ($waitViewAll && $waitLate->isNotEmpty())
            <ul class="divide-y divide-line border-t border-line">
                @foreach ($waitLate as $row)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-2.5 text-sm">
                        <span class="min-w-0 flex-1"><strong>{{ $row['name'] }}</strong> <span class="text-muted">· {{ $row['cra']?->displayName() ?? 'No CRA' }} · “{{ \Illuminate\Support\Str::limit($row['text'], 60) }}”</span></span>
                        @include('sms-reminders._clock', ['minutes' => $row['minutes']])
                        @if ($row['reminded'])
                            <span class="text-xs font-semibold text-muted">Reminded</span>
                        @endif
                        <a href="{{ $waitOpen($row) }}" class="inline-flex h-8 items-center rounded-full border border-line px-3 text-xs font-semibold hover:border-ink">Open</a>
                        <form method="POST" action="{{ route('sms-reminders.conversations.remind', $row['phone_key']) }}">
                            @csrf
                            <button type="submit" class="inline-flex h-8 items-center rounded-full border border-line px-3 text-xs font-semibold hover:border-ink">Remind CRA</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
