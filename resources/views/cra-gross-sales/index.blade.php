@php
    $link = fn (int $y) => route('cra-gross-sales.index', array_filter(['year' => $y, 'show' => $show === 'sales' ? null : $show]));
@endphp

<x-layouts.app title="CRA Gross Sales & IBSC">
    <div class="space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-xl font-semibold">CRA Gross Sales &amp; IBSC <span class="page-sub text-sm font-normal text-muted">Gross Sales, Net Income and Orders per month</span></h1>

            <div class="flex h-9 items-center rounded-lg border border-line bg-white text-sm">
                <a href="{{ $link($year - 1) }}" class="grid h-full w-8 place-items-center rounded-l-lg text-muted hover:text-brand-600" aria-label="Previous year">‹</a>
                <span class="px-2 font-semibold">{{ $year }}</span>
                <a href="{{ $link($year + 1) }}" class="grid h-full w-8 place-items-center rounded-r-lg text-muted hover:text-brand-600" aria-label="Next year">›</a>
            </div>
        </header>

        <details class="hint">
            <summary>How it works</summary>
        <div role="note" class="rounded-lg border border-[#e0b400]/60 bg-[#fff6d6] px-4 py-2 text-sm text-[#473821]">
            <span class="font-semibold">How it fills in:</span> Gross and Net Income come from each CRA's Actual Income card (a locked month from its locked copy); to change one, change it on Actual Income. The months Actual Income took from the CRD Sales Report sheet (January–August 2026) keep the figures once typed on this page.
            Only a month with Net Income below ₱{{ number_format($cap) }} counts (yellow), positive or negative: the year's Net Income adds up only those months, Gross adds up every month.
            A CRA's ACB = their Net Income × {{ rtrim(rtrim(number_format($rate * 100, 2), '0'), '.') }}%. The AI Engineer, Supervisor and Manager get the department's Net Income (TOTAL) × their rate.
            Orders and AOV come from Pancake POS by themselves, up to today: every order on the CRA's accounts from their CRD start, canceled included, deleted left out.
        </div>
        </details>

        @include('cra-gross-sales._table')
    </div>
</x-layouts.app>
