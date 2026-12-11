{{--
    Quick view under a section's table: Gross, AOV, # of orders, NET and Conversion for two days (daily) or two weeks
    (weekly), side by side, with a chart. Collapsible; the figures load from report-summary.quick-view while it is open
    (resources/js/report-summary-quick-view.js). It has no date filter of its own: it compares the day (or week) picked
    in its section with the one before.
    $qvMode: 'daily' | 'weekly'; $qvA, $qvB: the two days (Y-m-d) or the two weeks' first days; $qvWeeks (weekly): the
    week list, [value, label, disabled], for the labels.
--}}
@php
    $daily = $qvMode === 'daily';
    $qvLabel = $daily
        ? fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('D, M j')
        : fn (string $value) => collect($qvWeeks)->firstWhere('value', $value)['label'] ?? $value;
@endphp

<div class="qv" data-quick-view="{{ $qvMode }}" data-url="{{ route('report-summary.quick-view') }}">
    <div class="qv-bar">
        <button type="button" class="qv-toggle" aria-expanded="true" aria-controls="qv-body-{{ $qvMode }}">
            <svg class="qv-chev size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/></svg>
            <span class="qv-title">Quick view</span>
            <span class="qv-headline" data-qv-headline></span>
        </button>
        <div class="flex flex-wrap items-center gap-2 text-xs">
            {{-- No date picker of its own: it follows the section's day or week filter above. --}}
            <input type="hidden" data-qv-field="a" value="{{ $qvA }}">
            <input type="hidden" data-qv-field="b" value="{{ $qvB }}">
            <span class="qv-field">
                <span class="text-ink">{{ $qvLabel($qvA) }}</span>
                <span>vs</span>
                <span class="text-ink">{{ $qvLabel($qvB) }}</span>
            </span>
            <button type="button" class="qv-hide inline-flex h-9 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-brand-400 hover:text-brand-700" aria-controls="qv-body-{{ $qvMode }}">
                <span data-qv-hide-label>Hide</span>
            </button>
        </div>
    </div>

    <div class="qv-summary" data-qv-summary hidden></div>

    <div class="qv-body" id="qv-body-{{ $qvMode }}" data-qv-body>
        <div class="qv-tiles" data-qv-tiles role="group" aria-label="Figures. Pick one to chart it"></div>
        <div class="qv-chart-block">
            <div class="qv-chart-head">
                <h3 class="qv-eyebrow"><span data-qv-chart-title>Gross</span> <span class="qv-eyebrow-sub" data-qv-chart-window></span></h3>
                <div class="qv-legend" data-qv-legend></div>
            </div>
            <div class="qv-chart" data-qv-chart><div class="qv-tip" data-qv-tip hidden></div></div>
            <div class="qv-chips" data-qv-chips></div>
            <p class="qv-note">
                @if ($daily)
                    The day picked above vs the day before (change the day above to move it). Today is still going, so its figures are so far.
                @else
                    The week picked above vs the week before (change the week above to move it). A shorter week (this week so far, or a Week 5) is set beside the same number of days of the other week.
                @endif
            </p>
        </div>
    </div>
    <p class="qv-status" data-qv-status role="status" hidden></p>
</div>
