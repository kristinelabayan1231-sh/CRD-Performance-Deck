<x-layouts.app title="Exclusive Lead Tracker">
    <div class="rect-buttons flex flex-col">
        @php($goalView = $cra && request('goals') === 'month' && ! $search ? 'month' : 'day')
        @if ($cra)
            @include('exclusive-leads._header', ['headerCra' => $cra, 'tab' => 'leads', 'sub' => $goalView])
        @else
            <h1 class="mb-3 font-display text-[1.75rem] leading-tight font-extrabold tracking-tight">Exclusive Lead Tracker</h1>
        @endif

        @if ($cra)
            {{-- One toolbar: the day, search, Filters (priority, product, days) with chips, columns --}}
            @php($leadsOf = \App\Support\WorkingDate::leadDayFor($day))
            @php($oneDay = ! $search && ! $range && ! $wholeMonth)
            @php($removeUrl = fn (array $off) => request()->fullUrlWithQuery([...$off, 'page' => null, 'processed_page' => null]))
            @php($trackerChips = array_values(array_filter([
                $filters['type'] ? [\App\Models\Lead::TYPES[$filters['type']] ?? $filters['type'], $removeUrl(['type' => null])] : null,
                $filters['product'] ? [$filters['product'], $removeUrl(['product' => null])] : null,
                $range ? [\App\Http\Controllers\SegmentationController::periodLabel(...$range), $removeUrl(['from' => null, 'to' => null])] : null,
                $wholeMonth ? ['Whole '.$month->format('F'), $removeUrl(['view' => null])] : null,
            ])))
            <div data-goal-panel="day" @if ($goalView !== 'day') hidden @endif>
                @include('exclusive-leads._toolbar', ['bar' => [
                    'action' => route('exclusive-leads.index'),
                    'dayParam' => 'date',
                    'day' => $oneDay ? $day : null,
                    'today' => $today,
                    'min' => $cra->exclusive_from,
                    'dayLabel' => match (true) { (bool) $search => 'All days', (bool) $range => \App\Http\Controllers\SegmentationController::periodLabel(...$range), $wholeMonth => $month->format('F Y'), default => null },
                    'dayNote' => $oneDay && ! $leadsOf->isSameDay($day) ? 'leads of '.$leadsOf->format('M j') : null,
                    'searchName' => 'q',
                    'search' => $search,
                    'placeholder' => 'Name, number or order #',
                    'hidden' => ['cra' => $cra->id, 'date' => $oneDay ? $day->toDateString() : null, 'month' => $wholeMonth ? $month->format('Y-m') : null, 'view' => $wholeMonth ? 'month' : null],
                    'filters' => 'exclusive-leads._filters-panel',
                    'filtersCount' => count($trackerChips),
                    'chips' => $trackerChips,
                    'after' => 'segmentation._column-picker',
                ]])
                {{-- Texts sent: the CRA's texts on this day, with the sending controls --}}
                @php($strip = $readOnly ? null : \App\Support\SmsTextsStrip::for(auth()->user(), $cra, $oneDay ? $day : $today))
                {{-- The lists' Tick all / Untick all use the same day counts --}}
                @php($sendBar = $strip['bar'] ?? null)
                @if ($strip)
                    @include('exclusive-leads._texts-strip')
                @endif
            </div>
        @endif

        @if ($readOnly)
            <p class="mb-3 shrink-0 rounded-lg border border-line bg-white px-4 py-2 text-sm">
                <strong>View only.</strong> This is {{ $cra->displayName() }}'s list: you can look through it and copy contact numbers (right-click a row, or the copy button for the whole month), but not change anything.
            </p>
        @endif

        @if ($errors->hasAny(['effective_from', 'daily_leads', 'month_target', 'orders_per_day']))
            <p role="alert" class="mb-3 shrink-0 rounded-lg border border-coral/40 bg-coral/10 px-4 py-2 text-sm">Limits not saved. {{ $errors->first() }}</p>
        @endif

        @unless ($cra)
            <div class="rounded-2xl border border-line bg-white px-6 py-12 text-center shadow-sm">
                <p class="text-base font-semibold">{{ $canViewAll ? 'No CRA is on the Exclusive Lead Tracker yet.' : 'You are not on the Exclusive Lead Tracker.' }}</p>
                <p class="mt-1 text-sm text-muted">
                    {{ $canManageSettings ? 'Use Settings to move a CRA here from the Segmentation Tracker.' : ($canViewAll ? 'A supervisor with the right access can move a CRA here.' : 'Your leads are in the Segmentation Tracker.') }}
                </p>
                @if (! $canViewAll)
                    <a href="{{ route('segmentation.index') }}" class="mt-4 inline-block rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">Open Segmentation Tracker</a>
                @endif
            </div>
        @else
            @php($standard = $metrics['limits']['daily_leads'])
            @php($actual = $metrics['actual'])
            @php($targets = $metrics['targets'])
            @php($dow = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'])
            @php($firstWeekday = $month->startOfMonth()->dayOfWeek)
            {{-- The calendar and month arrows keep the Type and Product picked --}}
            @php($kept = array_filter(['cra' => $cra->id, 'type' => $filters['type'], 'product' => $filters['product']]))

            @if ($search)
                <p class="mb-3 shrink-0 rounded-lg border border-brand-200 bg-brand-50 px-4 py-2 text-sm">
                    Search results for <strong>“{{ $search }}”</strong> across all days in {{ $cra->is(auth()->user()) ? 'your leads' : $cra->displayName()."'s leads" }}.
                    <a href="{{ request()->fullUrlWithQuery(['q' => null, 'page' => null, 'processed_page' => null]) }}" class="ml-1 font-semibold text-brand-600 hover:underline">Clear search</a>
                </p>
            @else
            <div class="mb-3 gap-3 xl:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] [&:not([hidden])]:grid" data-goal-panel="month" @if ($goalView !== 'month') hidden @endif>
                {{-- Month calendar: pick the day --}}
                <x-panel :title="$month->format('F Y').' · pick a day'" accent="brand" icon="calendar" title-id="exclusive-calendar-title" :tinted="false" body-class="">
                    <x-slot:actions>
                        <nav class="flex items-center gap-1" aria-label="Month">
                            @if ($canPrev)
                                <a href="{{ route('exclusive-leads.index', [...$kept, 'month' => $prevMonth, 'goals' => 'month']) }}" aria-label="Previous month" class="grid size-8 place-items-center rounded-lg bg-white/70 text-muted hover:bg-white hover:text-brand-600">
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m15 6-6 6 6 6"/></svg>
                                </a>
                            @endif
                            @if ($nextMonth)
                                <a href="{{ route('exclusive-leads.index', [...$kept, 'month' => $nextMonth, 'goals' => 'month']) }}" aria-label="Next month" class="grid size-8 place-items-center rounded-lg bg-white/70 text-muted hover:bg-white hover:text-brand-600">
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9 6 6 6-6 6"/></svg>
                                </a>
                            @endif
                        </nav>
                    </x-slot:actions>
                    <div class="grid grid-cols-7 gap-1.5 p-3 sm:p-4">
                        @foreach ($dow as $name)
                            <div class="text-center text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">{{ $name }}</div>
                        @endforeach
                        @for ($blank = 0; $blank < $firstWeekday; $blank++)
                            <div aria-hidden="true"></div>
                        @endfor
                        @foreach ($metrics['days'] as $cell)
                            @php($cellDate = \Carbon\CarbonImmutable::parse($cell['date']))
                            @php($future = $cellDate->greaterThan($today))
                            @php($before = $cell['is_before_transfer'])
                            @php($selected = $cellDate->isSameDay($day))
                            @if ($future || $before)
                                <div aria-disabled="true" @class(['flex min-h-20 flex-col gap-0.5 rounded-lg border border-dashed border-line px-2 py-1.5 text-muted', 'opacity-60' => $before])>
                                    <span class="text-sm font-bold tabular-nums">{{ $cellDate->day }}</span>
                                    <span class="text-xs tabular-nums">{{ $before ? 'Before transfer' : number_format($cell['quota']) }}</span>
                                </div>
                            @else
                                <a href="{{ route('exclusive-leads.index', [...$kept, 'date' => $cell['date']]) }}" @if ($selected) aria-current="date" @endif
                                   @class(['flex min-h-20 flex-col gap-0.5 rounded-lg border px-2 py-1.5 text-left transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600',
                                       'border-brand-500 bg-brand-50 ring-2 ring-brand-200' => $selected,
                                       'border-line bg-white hover:border-brand-400' => ! $selected])>
                                    <span class="flex items-center justify-between text-sm font-bold tabular-nums">
                                        {{ $cellDate->day }}
                                        @if ($cellDate->isSameDay($today))
                                            <span class="hidden rounded-full bg-brand-100 px-1.5 text-[0.625rem] font-semibold text-brand-700 sm:inline">today</span><span class="size-1.5 rounded-full bg-brand-600 sm:hidden" title="Today"></span>
                                        @endif
                                    </span>
                                    <span class="text-xs text-muted tabular-nums" @if ($cell['day_leads'] !== $cell['new']) title="{{ number_format($cell['new']) }} new · {{ number_format($cell['day_leads'] - $cell['new']) }} carried over (they filled the day's list then)" @endif>{{ number_format($cell['day_leads']) }} {{ \Illuminate\Support\Str::plural('lead', $cell['day_leads']) }}</span>
                                    <span class="hidden text-xs text-muted tabular-nums sm:block">{{ number_format($cell['repeat']) }} repeat</span>
                                    <span class="hidden text-xs text-muted tabular-nums sm:block">{{ number_format($cell['retained']) }} retained</span>
                                    {{-- Confirmed already counts her normal orders on a day that counts them (November 2026); later days count exclusive only. --}}
                                    @php($allOrders = $cell['confirmed'])
                                    <span class="hidden text-xs text-muted tabular-nums sm:block" @if ($cell['counts_normal'] && $cell['outside_orders'] > 0) title="{{ number_format($cell['exclusive_orders']) }} from her exclusive leads · {{ number_format($cell['outside_orders']) }} from normal leads" @endif>{{ number_format($allOrders) }}{{ $cell['confirmed_goal'] > 0 ? '/'.number_format($cell['confirmed_goal']).' orders' : ' '.\Illuminate\Support\Str::plural('order', $allOrders) }}</span>
                                    @if ($cell['is_day_off'])
                                        <span class="hidden text-xs font-semibold text-muted sm:block">Day off</span>
                                    @endif
                                </a>
                            @endif
                        @endforeach
                    </div>
                    <p class="border-t border-line px-4 py-2 text-xs text-muted">Each day: new leads, then repeat (CRD) and retained (FSD) buyers from her exclusive leads, and all her confirmed orders (outside her exclusive leads too) out of the daily target. Dashed days have not started.
                        <a href="{{ route('segmentation.index', ['cra' => $cra->id, 'date' => $cra->exclusive_from->subDay()->toDateString()]) }}" class="font-medium text-brand-600 hover:underline">Days before the transfer are in the Segmentation Tracker.</a></p>
                </x-panel>

                {{-- Month goals --}}
                <x-panel :title="'Month goals · '.$cra->displayName()" accent="teal" icon="target" title-id="exclusive-goals-title" :tinted="false" body-class="">
                    <x-slot:badges><p class="text-xs text-muted">{{ $month->format('F') }} so far</p></x-slot:badges>
                    <div class="grid grid-cols-3 gap-2 p-4">
                        @include('exclusive-leads._ring', ['label' => 'Leads', 'value' => $actual['unique_leads'], 'target' => $targets['leads'], 'stroke' => 'stroke-brand-500', 'sub' => $standard.' a day'])
                        @include('exclusive-leads._ring', ['label' => 'Repeat purchases', 'value' => $actual['repeat'] + $actual['retained'], 'target' => $targets['repeat'], 'stroke' => 'stroke-teal-700', 'sub' => number_format($actual['repeat']).' repeat · '.number_format($actual['retained']).' retained'])
                        @include('exclusive-leads._ring', ['label' => 'Confirmed orders', 'value' => $actual['confirmed'], 'target' => $targets['confirmed_orders'], 'stroke' => 'stroke-coral-700', 'sub' => ($metrics['limits']['orders_rate_changed'] ? 'Across ' : number_format($targets['confirmed_orders_per_day']).' a day × ').$targets['working_days'].' working '.\Illuminate\Support\Str::plural('day', $targets['working_days'])])
                    </div>
                    <div class="grid gap-3 border-t border-line p-4 text-sm">
                        @php($aov = $actual['aov'])
                        <div>
                            <p class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="font-semibold">AOV</span>
                                <span class="tabular-nums"><strong class="text-lg">{{ $aov !== null ? '₱'.number_format($aov) : '—' }}</strong> <span class="text-muted">/ ₱{{ number_format($targets['high_aov_min']) }}</span></span>
                            </p>
                            <p class="text-xs {{ $aov === null ? 'text-muted' : ($aov >= $targets['high_aov_min'] ? 'text-teal-700' : 'text-coral-700') }}">
                                {{ $aov === null ? 'No confirmed orders yet.' : ($aov >= $targets['high_aov_min'] ? 'Meets the ₱'.number_format($targets['high_aov_min']).' High AOV line.' : '₱'.number_format($targets['high_aov_min'] - $aov).' below the ₱'.number_format($targets['high_aov_min']).' High AOV line.') }}
                            </p>
                        </div>
                        <div>
                            <p class="mb-1.5 font-semibold">Mix so far <span class="font-normal text-muted tabular-nums">({{ number_format(array_sum($actual['mix'])) }} listed)</span></p>
                            @include('exclusive-leads._mix', ['mix' => $actual['mix']])
                        </div>
                    </div>
                    <div class="border-t border-line bg-canvas/50 p-4 text-xs text-muted">
                        <strong class="text-ink">{{ number_format($targets['leads']) }} leads a month</strong> is the target, {{ $standard }} new leads a day until it's reached; leftovers carry on top. It can end short when too few leads qualify. Her leads stay with her all month.
                        <br><strong class="text-ink">{{ number_format($targets['confirmed_orders_per_day']) }} confirmed orders a day</strong> is the target, {{ number_format($targets['confirmed_orders']) }} across {{ $month->format('F') }}'s working days. A day off has no target.
                        @if ($quotaNote)
                            <br><strong class="text-ink">{{ $quotaNote }}</strong>
                            Planned {{ number_format($metrics['planned']['leads']) }}, {{ number_format($metrics['planned']['short_of_target']) }} short of the target.
                        @endif
                    </div>
                    @if ($holding ?? null)
                        {{-- Supervisors: hold more pool leads for her days ahead, HOLD_STEP at a time --}}
                        <form method="POST" action="{{ route('exclusive-leads.hold', $cra) }}" class="flex flex-wrap items-center justify-between gap-2 border-t border-line p-4 text-sm">
                            @csrf
                            <p><strong class="tabular-nums">{{ number_format($holding['held']) }}</strong> leads held for {{ $cra->displayName() }}'s days ahead, up to {{ number_format($holding['most']) }} this month. {{ number_format(\App\Services\ExclusiveLeads::autoHold()) }} are kept held on their own.</p>
                            @if ($holding['held'] < $holding['most'])
                                <button type="submit" class="h-9 rounded-lg bg-brand-600 px-3 text-sm font-semibold text-white hover:bg-brand-700">Load {{ number_format(min(\App\Services\ExclusiveLeads::holdStep(), $holding['most'] - $holding['held'])) }} more</button>
                            @endif
                        </form>
                    @endif
                </x-panel>
            </div>

            {{-- Month view: the month's whole list (listed so far, then held for the days ahead), the first 1,000 then 500 more a click --}}
            <section data-goal-panel="month" @if ($goalView !== 'month') hidden @endif aria-labelledby="month-list-title" class="mb-3 overflow-hidden rounded-2xl border border-line bg-white">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3">
                    <h2 id="month-list-title" class="text-sm font-semibold">{{ $month->format('F') }} leads · {{ $cra->displayName() }}
                        @if ($monthList)
                            <span class="font-normal text-muted">· showing {{ number_format($monthList['shown']) }} of {{ number_format($monthList['total']) }}</span>
                        @endif
                    </h2>
                    <span class="ml-auto flex items-center gap-1.5">
                        <button type="button" data-copy-all-phones="{{ $allPhonesUrl }}" class="flex h-8 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-ink disabled:opacity-60">
                            <svg data-copy-icon class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/></svg>
                            <svg data-copied-icon class="hidden size-3.5 text-teal-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12 5 5 9-9"/></svg>
                            <span data-copy-label>Copy all numbers</span>
                        </button>
                        @if ($exportUrl)
                            <a href="{{ $exportUrl }}" class="flex h-8 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-ink">Excel</a>
                        @endif
                    </span>
                </div>
                @if (! $monthList)
                    <p class="px-4 py-6 text-center text-sm text-muted">
                        <a href="{{ request()->fullUrlWithQuery(['goals' => 'month', 'shown' => null]) }}" class="font-semibold text-gold-text hover:underline">Load {{ $month->format('F') }}'s list</a>
                    </p>
                @elseif ($monthList['total'] === 0)
                    <p class="px-4 py-6 text-center text-sm text-muted">No leads for {{ $month->format('F') }} yet.</p>
                @else
                    <div class="max-h-[70vh] overflow-auto">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 bg-canvas text-left text-xs font-semibold tracking-wide text-muted uppercase">
                                <tr>
                                    <th scope="col" class="px-3 py-2 text-right">#</th>
                                    <th scope="col" class="px-3 py-2">Customer</th>
                                    <th scope="col" class="px-3 py-2">Contact #</th>
                                    <th scope="col" class="px-3 py-2">Product</th>
                                    <th scope="col" class="px-3 py-2 text-right">Qty</th>
                                    <th scope="col" class="px-3 py-2">Type</th>
                                    <th scope="col" class="px-3 py-2">Listed as</th>
                                    <th scope="col" class="px-3 py-2">Status</th>
                                    <th scope="col" class="px-3 py-2">Last listed</th>
                                    <th scope="col" class="px-3 py-2">Out of stock</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($monthList['rows'] as $row)
                                    @php($listLead = $row['lead'])
                                    <tr>
                                        <td class="px-3 py-1.5 text-right text-xs text-muted tabular-nums">{{ $loop->iteration }}</td>
                                        <td class="px-3 py-1.5 font-semibold whitespace-nowrap">{{ $listLead->customer_name }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">{{ $listLead->phone_number }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap">{{ $listLead->product_name }}</td>
                                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $listLead->qty_unknown ? '?' : $listLead->qty }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap">{{ $listLead->typeLabel() }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap text-muted">{{ $row['source'] ?? '—' }}</td>
                                        <td class="px-3 py-1.5"><span @class(['rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap',
                                            'bg-brand-100 text-ink' => $row['status'] === 'Pending', 'bg-teal/15 text-teal-700' => $row['status'] === 'Catered', 'border border-line text-muted' => $row['status'] === 'Upcoming'])>{{ $row['status'] }}</span></td>
                                        <td class="px-3 py-1.5 whitespace-nowrap text-muted">{{ $row['listed'] ? \Carbon\CarbonImmutable::parse($row['listed'])->format('M j').($row['times'] > 1 ? ' · '.$row['times'].'×' : '') : '—' }}</td>
                                        <td class="px-3 py-1.5 whitespace-nowrap text-muted">{{ $listLead->est_out_of_stock_date?->format('M j, Y') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($monthList['shown'] < $monthList['total'])
                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line px-4 py-3 text-sm">
                            <p class="text-muted">{{ number_format($monthList['total'] - $monthList['shown']) }} more for {{ $month->format('F') }}.</p>
                            <a href="{{ request()->fullUrlWithQuery(['goals' => 'month', 'shown' => $monthList['shown'] + \App\Http\Controllers\ExclusiveLeadController::MONTH_LIST_STEP]) }}#month-list-title"
                               class="h-9 rounded-lg bg-brand-600 px-3 text-sm leading-9 font-semibold text-white hover:bg-brand-700">Show {{ number_format(min(\App\Http\Controllers\ExclusiveLeadController::MONTH_LIST_STEP, $monthList['total'] - $monthList['shown'])) }} more</a>
                        </div>
                    @endif
                @endif
            </section>

            <div data-goal-panel="day" @if ($goalView !== 'day') hidden @endif>
            @if ($range)
                <p class="mb-3 shrink-0 rounded-lg border border-brand-200 bg-brand-50 px-4 py-2 text-sm">
                    <strong>{{ number_format(count($listedDays)) }} different {{ \Illuminate\Support\Str::plural('lead', count($listedDays)) }}</strong> on {{ $cra->is(auth()->user()) ? 'your' : $cra->displayName()."'s" }} lists {{ \App\Http\Controllers\SegmentationController::periodLabel(...$range) }}, each listed once below.
                    <a href="{{ request()->fullUrlWithQuery(['from' => null, 'to' => null, 'page' => null, 'processed_page' => null]) }}" class="ml-1 font-semibold text-brand-600 hover:underline">Clear range</a>
                </p>
            @elseif ($wholeMonth)
                <p class="mb-3 shrink-0 rounded-lg border border-brand-200 bg-brand-50 px-4 py-2 text-sm">
                    <strong>{{ number_format($actual['unique_leads']) }} different {{ \Illuminate\Support\Str::plural('lead', $actual['unique_leads']) }}</strong> on {{ $cra->is(auth()->user()) ? 'your' : $cra->displayName()."'s" }} {{ $month->format('F') }} lists so far, plus <strong>{{ number_format($upcomingCount) }} upcoming</strong> held for the days ahead, out of the {{ number_format($targets['leads']) }} target. Upcoming leads can't be worked until they are handed out on their day.
                </p>
            @else
            {{-- The selected day --}}
            @php($quota = $dayMetrics['quota'])
            @php($dayAov = $dayMetrics['aov'])
            @php($pct = fn (int|float $done, int|float $goal) => $goal > 0 ? min(100, round($done / $goal * 100)) : 0)
            @php($repeatDone = $dayMetrics['repeat'] + $dayMetrics['retained'])
            @php($monthConfirmedPct = $pct($actual['confirmed'], $targets['confirmed_orders']))
            @php($priorityParts = [ 'shared' => ["Free buddy's customer", '#0f766e'], 'fsa' => ["FSA's customer", '#8b5cf6'], 'high_value' => ['High AOV / VIP', '#ffc21a'], 'handled' => ['Handled twice', '#14b8a6'], 'tagged' => ['Tagged', '#f43f5e'], 'page' => ['Old page customer', '#f59e0b'], 'random' => ['Random', '#0ea5e9'], ])
            @php($mixTotal = array_sum($dayMetrics['mix']))
            @php($leftover = $dayMetrics['mix']['leftover'] ?? 0)
            @php($priorityUsed = collect($priorityParts)->map(fn ($part, $key) => $dayMetrics['mix'][$key] ?? 0)->filter())
            @php($card = 'flex flex-col gap-[9px] rounded-2xl border border-line bg-white px-[18px] py-4')
            @php($iconTile = 'grid size-7 place-items-center rounded-[9px]')
            {{-- The day's goals: one card each, its own colour, then the day's mix by priority --}}
            <section aria-label="The day's goals" class="mb-3 flex flex-wrap gap-3">
                @if ($dayMetrics['is_history'])
                    <p class="w-full text-xs text-muted"><span class="rounded-full bg-canvas px-2 py-0.5 font-semibold">History</span> leads she already had</p>
                @endif
                <div class="{{ $card }} flex-[1_1_220px]">
                    <p class="flex items-center gap-2 text-xs font-semibold"><span class="{{ $iconTile }} bg-[#ccfbf1]"><svg class="size-[15px]" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M17 11l2 2 4-4"/></svg></span>Leads worked</p>
                    <p><span class="font-display text-2xl font-extrabold tabular-nums">{{ number_format($dayMetrics['worked']) }}</span> <span class="text-sm font-semibold text-muted">of {{ number_format($dayMetrics['listed']) }}</span></p>
                    <div class="h-[7px] overflow-hidden rounded-full bg-[#efefec]" aria-hidden="true"><div class="h-full rounded-full bg-[#14b8a6]" style="width: {{ $pct($dayMetrics['worked'], $dayMetrics['listed']) }}%"></div></div>
                    <p class="text-xs text-muted"><b class="text-[#0f766e]">{{ $pct($dayMetrics['worked'], $dayMetrics['listed']) }}%</b> · {{ $dayMetrics['left'] > 0 ? number_format($dayMetrics['left']).' left'.($day->isSameDay($today) ? ' for tomorrow' : '') : ($dayMetrics['listed'] > 0 ? 'All handled' : 'Nothing listed') }}</p>
                </div>
                <div class="{{ $card }} flex-[1_1_220px]">
                    <p class="flex items-center gap-2 text-xs font-semibold"><span class="{{ $iconTile }} bg-[#fff4cc]"><svg class="size-[15px]" viewBox="0 0 24 24" fill="none" stroke="#8a6100" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.3L21 8M21 3v5h-5M21 12a9 9 0 0 1-15.5 6.3L3 16M3 21v-5h5"/></svg></span>Repeat purchases</p>
                    <p><span class="font-display text-2xl font-extrabold tabular-nums">{{ number_format($repeatDone) }}</span> <span class="text-sm font-semibold text-muted">of {{ number_format($dayMetrics['repeat_goal']) }} goal</span></p>
                    <div class="h-[7px] overflow-hidden rounded-full bg-[#efefec]" aria-hidden="true"><div class="h-full rounded-full" style="width: {{ $pct($repeatDone, $dayMetrics['repeat_goal']) }}%; background-color: #ffc21a"></div></div>
                    <p class="text-xs text-muted">{{ number_format($dayMetrics['repeat']) }} repeat · {{ number_format($dayMetrics['retained']) }} retained · goal {{ $targets['repeat_percent'] }}% of {{ number_format($quota) }}</p>
                </div>
                <div class="{{ $card }} flex-[1_1_220px]">
                    <p class="flex items-center gap-2 text-xs font-semibold"><span class="{{ $iconTile }} bg-[#ede9fe]"><svg class="size-[15px]" viewBox="0 0 24 24" fill="none" stroke="#6d28d9" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></span>Confirmed orders
                        @if ($dayMetrics['is_day_off'])<span class="ml-auto rounded-full bg-[#f1f1ef] px-2 py-0.5 text-[0.6875rem] font-semibold text-muted">Day off</span>@endif
                    </p>
                    <p><span class="font-display text-2xl font-extrabold tabular-nums">{{ number_format($dayMetrics['confirmed']) }}</span> <span class="text-sm font-semibold text-muted">{{ $dayMetrics['confirmed_goal'] > 0 ? 'of '.number_format($dayMetrics['confirmed_goal']).($day->isSameDay($today) ? ' today' : '') : ($day->isSameDay($today) ? 'today · no target' : 'no target') }}</span></p>
                    <div class="h-[7px] overflow-hidden rounded-full bg-[#efefec]" aria-hidden="true"><div class="h-full rounded-full bg-[#8b5cf6]" style="width: {{ $dayMetrics['confirmed_goal'] > 0 ? $pct($dayMetrics['confirmed'], $dayMetrics['confirmed_goal']) : $monthConfirmedPct }}%"></div></div>
                    <p class="text-xs text-muted">Month: <b class="text-[#6d28d9]">{{ number_format($actual['confirmed']) }} of {{ number_format($targets['confirmed_orders']) }}</b> · {{ $monthConfirmedPct }}%</p>
                </div>
                <div class="{{ $card }} flex-[1_1_220px]">
                    <p class="flex items-center gap-2 text-xs font-semibold"><span class="{{ $iconTile }} bg-[#ffedd5]"><svg class="size-[15px]" viewBox="0 0 24 24" fill="none" stroke="#c2410c" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M7 21V3h6a5 5 0 0 1 0 10H7M4 7h16M4 10h16"/></svg></span>AOV</p>
                    <p><span @class(['font-display text-2xl font-extrabold tabular-nums', 'text-[#9a9a94]' => $dayAov === null])>{{ $dayAov !== null ? '₱'.number_format($dayAov) : '—' }}</span> <span class="text-sm font-semibold text-muted">target ₱{{ number_format($targets['high_aov_min']) }}</span></p>
                    <div class="h-[7px] overflow-hidden rounded-full bg-[#efefec]" aria-hidden="true"><div class="h-full rounded-full bg-[#f97316]" style="width: {{ $pct($dayAov ?? 0, $targets['high_aov_min']) }}%"></div></div>
                    <p class="text-xs text-muted">{{ $dayAov === null ? 'No orders yet'.($day->isSameDay($today) ? ' today' : '') : ($dayAov >= $targets['high_aov_min'] ? 'Meets ₱'.number_format($targets['high_aov_min']) : '₱'.number_format($targets['high_aov_min'] - $dayAov).' below ₱'.number_format($targets['high_aov_min'])) }}</p>
                </div>
                <div class="{{ $card }} flex-[1.6_1_340px] gap-2">
                    <p class="flex justify-between text-xs font-semibold">Mix by priority
                        <a href="{{ route('exclusive-leads.index', [...$kept, 'date' => $day->toDateString(), 'goals' => 'month']) }}#month-list-title" class="font-semibold text-gold-text hover:underline">Month's list →</a>
                    </p>
                    @if ($mixTotal > 0)
                        <p class="text-xs text-muted"><b class="text-ink">{{ number_format($leftover) }} leftover</b> ({{ round($leftover / $mixTotal * 100) }}%) · <b class="text-ink">{{ number_format($mixTotal - $leftover) }} priority</b>{{ $priorityUsed->isNotEmpty() ? ':' : '' }}</p>
                        <div class="grid grid-cols-[150px_minmax(0,1fr)_28px] items-center gap-x-2.5 gap-y-1.5 text-xs font-semibold">
                            @foreach ($priorityUsed as $key => $count)
                                @php([$label, $colour] = $priorityParts[$key])
                                <span class="flex items-center gap-1.5"><span class="size-2 rounded-full" style="background-color: {{ $colour }}" aria-hidden="true"></span>{{ $label }}</span>
                                <span class="h-2 overflow-hidden rounded-full bg-[#efefec]" aria-hidden="true"><span class="block h-full rounded-full" style="width: {{ round($count / $priorityUsed->max() * 100) }}%; background-color: {{ $colour }}"></span></span>
                                <span class="text-right tabular-nums">{{ number_format($count) }}</span>
                            @endforeach
                        </div>
                    @else
                        <p class="text-xs text-muted">No leads listed this day.</p>
                    @endif
                    @if ($dayMetrics['pos'] > 0)
                        <p class="text-xs text-muted">Plus {{ number_format($dayMetrics['pos']) }} of her own POS {{ \Illuminate\Support\Str::plural('sale', $dayMetrics['pos']) }}, not counted in the quota.</p>
                    @endif
                </div>
            </section>
            @endif
            </div>
            @endif

            @php($lockAssignee = true)
            @php($switch = $unprocessed && $processed ? ['unprocessed' => $unprocessed->total(), 'processed' => $processed->total()] + ($claimed ? ['claimed' => $claimed->total()] : []) : null)
            {{-- The list, with the customer panel beside it once a customer is open (wide screens), as on the Segmentation Tracker --}}
            <div class="flex-col gap-3 [&:not([hidden])]:flex lg:items-start lg:[&:not([hidden])]:grid lg:has-[>[data-spiels-panel]:not([hidden])]:grid-cols-[minmax(0,1fr)_22rem]" data-goal-panel="day" @if ($goalView !== 'day') hidden @endif>
            <div class="flex min-w-0 flex-col gap-3">
                @if ($unprocessed)
                    @include('segmentation._section', [
                        'leads' => $unprocessed, 'id' => 'unprocessed', 'title' => 'Pending',
                        'hint' => 'No status or contact date yet: pick a customer and reach out. Right-click a row to mark it catered.',
                        'empty' => $search ? 'No pending leads match this search.' : ($filters['type'] || $filters['product'] ? 'Nothing pending for this filter.' : ($range ? 'Nothing pending on these days\' lists.' : ($wholeMonth ? 'Nothing pending on this month\'s lists.' : ($dayMetrics['listed'] === 0 && ! $day->isSameDay($today) ? 'No leads were listed this day.' : 'Nothing pending for this day.')))),
                    ])
                @endif
                @if ($processed)
                    @include('segmentation._section', [
                        'leads' => $processed, 'id' => 'processed', 'title' => 'Catered',
                        'hint' => 'Status or contact date set, or marked as catered. Right-click a row to unmark it.',
                        'empty' => $search ? 'No catered leads match this search.' : ($filters['type'] || $filters['product'] ? 'No catered customers for this filter yet.' : ($range ? 'No catered customers on these days\' lists yet.' : ($wholeMonth ? 'No catered customers on this month\'s lists yet.' : 'No catered customers for this day yet.'))),
                    ])
                @endif
                @if ($claimed)
                    @include('segmentation._section', [
                        'leads' => $claimed, 'id' => 'claimed', 'title' => 'Claimed', 'accent' => 'brand', 'icon' => 'users',
                        'hint' => 'Customers this CRA claimed, from any day. A claimed customer whose lead another CRA already worked shows with that lead: call them, their next lead is this CRA\'s.',
                        'empty' => $search || $filters['type'] || $filters['product'] ? 'No claimed customers match this filter.' : 'No claimed customers yet. Claim one on My dashboard.',
                    ])
                @endif
            </div>
            @include('segmentation._spiels-panel', ['docked' => true])
            </div>
        @endunless
    </div>

    @if ($cra)
        <dialog id="expand-dialog" aria-labelledby="expand-title" class="m-auto h-[90dvh] w-[min(96rem,calc(100%-2rem))] overflow-hidden rounded-xl p-0 shadow-2xl backdrop:bg-ink/40">
            <div class="flex h-full flex-col">
                <div class="flex shrink-0 items-center justify-between gap-4 border-b border-line px-5 py-3">
                    <h2 id="expand-title" class="text-base font-semibold" data-expand-title></h2>
                    <button type="button" data-expand-close aria-label="Close" class="rounded-lg p-1.5 text-muted hover:bg-canvas hover:text-ink">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
                    </button>
                </div>
                <iframe title="Full list" class="min-h-0 w-full flex-1 border-0" src="about:blank"></iframe>
            </div>
        </dialog>
        @include('segmentation._note-dialog')
        @include('segmentation._recording-dialog')
    @endif

    {{-- Settings: managers' sections, and the CRA's own Templates and Schedule for whoever texts for them --}}
    @php($settingsTexts = $cra && ! $readOnly && auth()->user()->can('sms_reminders.view') && ($cra->is(auth()->user()) || auth()->user()->can('sms_reminders.view_all')))
    @if ($cra && ($canManageSettings || $canSetLimits || $buddyCras || $settingsTexts))
        @include('exclusive-leads._settings')
        <script>
            document.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));
        </script>
    @endif
</x-layouts.app>
