{{-- Texts tab: who the phone texts first. Rates: live check of 5,246 customers texted Nov 23–Dec 10, 2026 (any Pancake order within 7 days). --}}
@php
    use App\Models\RestockReminder;

    $tiers = [
        RestockReminder::CHANCE_LIKELY => ['Likely to reorder', '2.4%', 'order within 7 days', '3+ past orders, or due by their own reorder rhythm, or 0–7 days after run-out', '', 'sent first'],
        RestockReminder::CHANCE_MAYBE => ['Maybe', '1.1%', 'order within 7 days', '2 past orders, or spent ₱3,000+, or ordered in the last 30 days', 'bg-teal', 'next'],
        RestockReminder::CHANCE_UNLIKELY => ['Unlikely', '0.5%', 'order within 7 days', 'One past order, months ago', 'bg-muted/40', 'only when the others run out'],
        RestockReminder::CHANCE_HIGH_RTS => ['High RTS', '50%+', 'of their orders returned', 'Only with 3+ orders (canceled ones don\'t count). Never prioritized, whatever else they qualify for', 'bg-coral', 'last in line'],
    ];
    $most = max(1, ...array_map(fn ($chance) => $waitingByChance[$chance] ?? 0, array_keys($tiers)));
@endphp
<section aria-labelledby="who-first-title" class="rounded-2xl border border-line bg-white">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5">
        <h2 id="who-first-title" class="text-[0.9375rem] font-bold">Who gets texted first</h2>
        <span class="text-xs text-muted">The phone sends from the top: follow-ups, then likely to reorder first, then by run-out day</span>
    </div>
    <div class="grid sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($tiers as $chance => [$name, $rate, $rateLabel, $rule, $bar, $turn])
            @php($waiting = $waitingByChance[$chance] ?? 0)
            <div @class(['grid content-start gap-1.5 border-line px-4 py-3', 'xl:border-l' => ! $loop->first, 'border-t sm:border-t-0' => ! $loop->first])>
                @if ($chance === RestockReminder::CHANCE_HIGH_RTS)
                    <span class="justify-self-start rounded-full bg-coral/15 px-2.5 py-0.5 text-xs font-bold text-coral-700">{{ $name }}</span>
                @else
                    <p class="text-sm font-bold">{{ $name }}</p>
                @endif
                <p class="font-display text-2xl leading-tight font-extrabold tabular-nums">{{ $rate }} <span class="font-sans text-xs font-semibold text-muted">{{ $rateLabel }}</span></p>
                <p class="text-xs text-muted">{{ $rule }}</p>
                <div class="h-2 overflow-hidden rounded-full bg-line" aria-hidden="true"><div class="h-full rounded-full {{ $bar }}" style="width: {{ round(100 * $waiting / $most) }}%; {{ $bar === '' ? 'background-color: #ffc21a' : '' }}"></div></div>
                <p class="text-xs text-muted tabular-nums">{{ number_format($waiting) }} waiting · {{ $turn }}</p>
            </div>
        @endforeach
    </div>
    <div class="grid gap-x-4 gap-y-1 border-t border-line px-4 py-2.5 text-[0.8125rem] lg:grid-cols-2">
        <p><b>Follow-ups</b> keep their half of the daily limit. When today's follow-ups don't fill it, <b>late follow-ups</b> (any day late) take the free room, likely first.</p>
        <p><b>RTS %</b> shows on every customer: returned ÷ their orders, canceled left out. Customers set by a CRA (scheduled follow-ups, reserve texts) always go first.</p>
    </div>
</section>
