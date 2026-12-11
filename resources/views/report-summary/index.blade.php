@php
    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm text-ink normal-case focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $state = array_filter([
        'period' => $mode, 'month' => $month->format('Y-m'), 'week' => $period['number'] ?? null, 'date' => $day->toDateString(),
        'to' => $isRange ? $rangeEnd->toDateString() : null,
    ]);
    $dayLink = fn (\Carbon\CarbonImmutable $d) => route('report-summary.index', [...\Illuminate\Support\Arr::except($state, 'to'), 'date' => $d->toDateString()]);
    $dayTitle = $isRange
        ? 'Daily sales report · '.$day->format($rangeEnd->isSameYear($day) ? 'M j' : 'M j, Y').' – '.$rangeEnd->format('M j, Y')
        : 'Daily sales report · '.$day->format('D, M j, Y');
@endphp

<x-layouts.app title="Report Summary">
    <div class="space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-xl font-semibold">Report Summary <span class="page-sub text-sm font-normal text-muted">Customer Retention Department</span></h1>
            <span class="text-xs text-muted">Pancake synced {{ $lastSync ? $lastSync->timezone(config('segmentation.timezone'))->format('M j, g:i A') : 'never for '.$today->format('M j') }}</span>
        </header>

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        @if ($missingAccounts->isNotEmpty())
            <div role="status" class="rounded-lg border border-line bg-white px-4 py-3 text-sm">
                No Pancake account set for {{ $missingAccounts->map->displayName()->join(', ', ' and ') }}, so their orders and sales show as 0.
                @can('user_access.manage') <a href="{{ route('user-access.index') }}" class="font-semibold text-brand-600 hover:underline">Set it in User Access</a>. @endcan
            </div>
        @endif

        {{-- Every control below belongs to this one form, so changing the week keeps the day and the other way round. --}}
        <form id="report-filters" method="GET" action="{{ route('report-summary.index') }}" class="hidden"></form>

        {{-- Weekly (or month to date) --}}
        <x-panel :title="$period['title'].' · '.$period['label']" icon="calendar" title-id="period-title" :tinted="false" body-class="">
            <x-slot:badges>
                <span class="rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-brand-700 shadow-sm">{{ $mode === 'mtd' ? 'Month to date' : 'Weekly' }}</span>
            </x-slot:badges>
            <x-slot:actions>
                <div class="flex rounded-lg border border-line bg-white p-0.5 text-xs font-semibold" role="radiogroup" aria-label="Weekly section shows">
                    @foreach (['week' => 'Week', 'mtd' => 'Month to date'] as $value => $label)
                        <label class="cursor-pointer">
                            <input type="radio" name="period" value="{{ $value }}" form="report-filters" class="peer sr-only" onchange="this.form.submit()" @checked($mode === $value)>
                            <span class="block rounded-md px-3 py-1 text-muted peer-checked:bg-brand-600 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-brand-200">{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                <label class="flex items-center gap-1.5 font-semibold text-muted">
                    <span class="sr-only">Month</span>
                    <input type="month" name="month" form="report-filters" value="{{ $month->format('Y-m') }}" max="{{ $today->format('Y-m') }}" onchange="this.form.submit()" class="{{ $control }}">
                </label>
                @if ($mode === 'week')
                    <label>
                        <span class="sr-only">Week</span>
                        <select name="week" form="report-filters" onchange="this.form.submit()" class="{{ $control }}">
                            @foreach ($weeks as $w)
                                <option value="{{ $w['number'] }}" @selected($w['number'] === $period['number']) @disabled($w['start']->greaterThan($today))>Week {{ $w['number'] }} · {{ $w['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                {{-- Saves the section's tables, scrolled parts too, as one PNG (resources/js/report-summary-shot.js). --}}
                <button type="button" data-rs-shot="rs-shot-period" data-rs-shot-title="Report Summary · {{ $period['title'] }} · {{ $period['label'] }}" data-rs-shot-file="Report Summary - {{ $mode === 'mtd' ? 'Month to date' : 'Week '.$period['number'] }} - {{ $period['from']->toDateString() }} to {{ $period['to']->toDateString() }}.png"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-brand-400 hover:text-brand-700 disabled:opacity-60">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                    <span data-rs-shot-label>Screenshot</span>
                </button>
            </x-slot:actions>

            <div id="rs-shot-period" class="rounded-b-2xl bg-white">
                @include('report-summary._table', ['report' => $periodReport, 'perCra' => false])
            </div>
            @include('report-summary._quick-view', ['qvMode' => 'weekly', 'qvA' => $quickWeekA, 'qvB' => $quickWeekB, 'qvWeeks' => $quickWeeks])
        </x-panel>

        <div class="flex items-center gap-3 text-[0.6875rem] font-semibold tracking-widest text-muted uppercase" aria-hidden="true">
            <span class="h-px flex-1 bg-line"></span>compare with<span class="h-px flex-1 bg-line"></span>
        </div>

        {{-- Daily --}}
        <x-panel :title="$dayTitle" accent="sky" icon="clock" title-id="day-title" :tinted="false" body-class="">
            <x-slot:badges>
                <span class="rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-[#156c8c] shadow-sm">{{ $isRange ? count($dayReports).' days' : ($day->equalTo($today) ? 'Today' : 'Daily') }}</span>
            </x-slot:badges>
            <x-slot:actions>
                @unless ($isRange)
                    <a href="{{ $dayLink($day->subDay()) }}" class="grid size-9 place-items-center rounded-lg border border-line bg-white text-muted hover:border-brand-400 hover:text-brand-600" aria-label="Day before">‹</a>
                @endunless
                <label class="flex items-center gap-1.5 text-xs font-semibold text-muted">
                    <span @class(['sr-only' => ! $isRange])>From</span>
                    <input type="date" name="date" form="report-filters" value="{{ $day->toDateString() }}" max="{{ $today->toDateString() }}" onchange="this.form.submit()" class="{{ $control }}">
                </label>
                @if (! $isRange && $day->lessThan($today))
                    <a href="{{ $dayLink($day->addDay()) }}" class="grid size-9 place-items-center rounded-lg border border-line bg-white text-muted hover:border-brand-400 hover:text-brand-600" aria-label="Day after">›</a>
                @endif
                <label class="flex items-center gap-1.5 text-xs font-semibold text-muted">
                    To
                    <input type="date" name="to" form="report-filters" value="{{ $isRange ? $rangeEnd->toDateString() : '' }}" min="{{ $day->toDateString() }}" max="{{ $today->toDateString() }}" onchange="this.form.submit()" class="{{ $control }}" aria-describedby="day-range-hint">
                </label>
                @if ($isRange)
                    <a href="{{ $dayLink($day) }}" class="text-xs font-semibold text-brand-600 hover:underline">Single day</a>
                @endif
                {{-- Saves the section's tables, scrolled parts too, as one PNG (resources/js/report-summary-shot.js). --}}
                <button type="button" data-rs-shot="rs-shot-day" data-rs-shot-title="Report Summary · {{ $dayTitle }}" data-rs-shot-file="Report Summary - Daily - {{ $day->toDateString() }}{{ $isRange ? ' to '.$rangeEnd->toDateString() : '' }}.png"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-brand-400 hover:text-brand-700 disabled:opacity-60">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg>
                    <span data-rs-shot-label>Screenshot</span>
                </button>
            </x-slot:actions>

            @if ($isRange)
                <p id="day-range-hint" class="border-b border-line px-4 py-2 text-xs text-muted">
                    One table per day, oldest first. Scroll sideways to compare days.
                    @if ($isCapped) Showing the first {{ \App\Http\Controllers\ReportSummaryController::MAX_RANGE_DAYS }} days. @endif
                </p>
                <div id="rs-shot-day" class="overflow-x-auto overscroll-x-contain rounded-b-2xl bg-white" tabindex="0" aria-label="Daily tables, scroll sideways">
                    {{-- Each day is its own card on a grey gap, with a tinted date bar, so where one day ends and the next starts is plain. --}}
                    <div class="flex w-max gap-4 bg-canvas p-3">
                        @foreach ($dayReports as $entry)
                            <section class="w-[93.5rem] shrink-0 rounded-xl border border-[#9fd3e8] bg-white shadow-sm" aria-labelledby="day-{{ $entry['day']->toDateString() }}">
                                <div class="rounded-t-xl border-b border-[#9fd3e8] bg-[#ebf7fc]">
                                    <h3 id="day-{{ $entry['day']->toDateString() }}" class="sticky left-0 inline-block px-4 py-2 text-sm font-bold text-[#156c8c]">
                                        {{ $entry['day']->format('D, M j') }}
                                        @if ($entry['day']->equalTo($today)) <span class="ml-1 rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-[#156c8c]">Today</span> @endif
                                    </h3>
                                </div>
                                @include('report-summary._table', ['report' => $entry['report'], 'perCra' => true, 'scroll' => false])
                            </section>
                        @endforeach
                    </div>
                </div>
            @else
                <p id="day-range-hint" class="sr-only">Pick a To date to show each day of a range side by side.</p>
                <div id="rs-shot-day" class="rounded-b-2xl bg-white">
                    @include('report-summary._table', ['report' => $dayReport, 'perCra' => true])
                </div>
            @endif
            @include('report-summary._quick-view', ['qvMode' => 'daily', 'qvA' => $rangeEnd->toDateString(), 'qvB' => $rangeEnd->subDay()->toDateString()])
        </x-panel>

        <noscript><button type="submit" form="report-filters" class="h-9 rounded-lg bg-brand-600 px-4 text-sm font-semibold text-white">Apply</button></noscript>

        <details class="rounded-xl bg-white p-4 text-sm shadow-sm">
            <summary class="cursor-pointer font-semibold">How the numbers are worked out</summary>
            <dl class="mt-3 grid gap-x-6 gap-y-2 text-muted sm:grid-cols-2">
                <div><dt class="font-semibold text-ink">Orders and gross sales (Broadcast, Segmentation)</dt><dd>The same numbers as Conversion Breakdown: the CRA's own Pancake POS orders tagged CRD - BROADCAST or CRD - SEGMENTATION. Order counts leave canceled and deleted orders out; gross sales count every status.</dd></div>
                <div><dt class="font-semibold text-ink">Total gross sales (BC &amp; SC)</dt><dd>Gross sales (Broadcast) + Gross sales (Segmentation).</dd></div>
                <div><dt class="font-semibold text-ink">AOV</dt><dd>Total gross sales ÷ (Orders BC + Orders SC). Shows — for a CRA with no orders.</dd></div>
                <div><dt class="font-semibold text-ink">Leads, Engagement, Conv %</dt><dd>Leads and Engagement are each CRA's Daily I.S. totals: the PC Report's Total Inquiries and Total Engagement on the product pages, added up over the days shown. Conv % = (Orders BC + Orders SC) ÷ Engagement.</dd></div>
                <div><dt class="font-semibold text-ink">Net income and I.BSC %</dt><dd>Net income = the CRA card's NET INCOME in the Daily I.S., added up over the days shown. I.BSC % = Net income ÷ Total gross sales (BC &amp; SC). Average IBSC per CRA = Net income ÷ CRAs on duty.</dd></div>
                <div><dt class="font-semibold text-ink">No. of Customer Retention Associates (On Duty)</dt><dd>CRAs who clicked "Log in" in the Segmentation Tracker that day (the real date).</dd></div>
                <div><dt class="font-semibold text-ink">Average Sales per Customer Retention Associate</dt><dd>Gross sales (Broadcast) ÷ CRAs on duty. The per-CRA lines are under the daily table only, as in the CRD sheet.</dd></div>
                <div class="sm:col-span-2"><dt class="font-semibold text-ink">Weeks and month to date</dt><dd>Weeks run 1–7, 8–14… from the 1st, as in Conversion Breakdown. Month to date runs from the 1st to today (the whole month for a past month). The daily section picks its day on its own, so any day can be compared with any week. Pick a To date to show a range of days (up to 31), one table per day side by side; scroll sideways to compare them.</dd></div>
            </dl>
        </details>
    </div>
</x-layouts.app>
