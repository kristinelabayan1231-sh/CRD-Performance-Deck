<x-layouts.app title="Exclusive Lead Tracker">
    <div class="flex flex-col">
        @php($goalView = $cra && request('goals') === 'month' && ! $search ? 'month' : 'day')
        @php($roundButton = 'relative grid size-10 place-items-center rounded-full border border-line bg-white text-ink transition hover:border-ink')
        {{-- One row, as on the Segmentation Tracker: the title, the tracker's tabs, then the day, My schedule and Settings --}}
        <div class="mb-3 flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2">
            <h1 class="text-xl font-semibold" title="{{ $readOnly ? 'Pick a day to see its leads.' : 'Pick a day, then update the leads below.' }}">Exclusive Lead Tracker</h1>
            @if ($cra)
                @include('segmentation._tabs', ['exclusiveCra' => $cra, 'tabsOnly' => true])
            @endif

            <div class="ml-auto flex items-center gap-1.5">
                @if ($cra)
                    {{-- The real day picked and the lead day its leads come from --}}
                    @php($pairedLeadDay = \App\Support\WorkingDate::leadDayFor($day))
                    <span class="inline-flex h-10 cursor-help items-center gap-1.5 rounded-full bg-brand-100 px-3.5 text-[0.8125rem] font-bold whitespace-nowrap text-ink"
                          title="This page goes by the real date (today is {{ \App\Support\WorkingDate::realToday()->format('M j') }}). Each day's leads come from the lead day paired with it.">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                        {{ $day->format('D, M j') }}
                        @unless ($pairedLeadDay->isSameDay($day))
                            <small class="text-[0.6875rem] font-medium text-ink/70">leads of {{ $pairedLeadDay->format('M j') }}</small>
                        @endunless
                    </span>
                @endif
                @if (auth()->user()->role?->slug === \App\Models\Role::CRA)
                    {{-- Opens the on-duty pop-up: log in for today, and the calendar to set days off ahead --}}
                    <button type="button" data-schedule-open title="My schedule" aria-label="My schedule" class="{{ $roundButton }}">
                        <svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                    </button>
                @endif
                @if ($canManageSettings || $canSetLimits)
                    <button type="button" onclick="document.getElementById('exclusive-settings').showModal()" aria-haspopup="dialog" title="Settings" aria-label="Settings" class="{{ $roundButton }}">
                        <svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg>
                    </button>
                @endif
            </div>
        </div>

        @if ($cra)
            {{-- Same search and filters as the Segmentation Tracker, in one bar --}}
            <div class="mb-3 shrink-0 rounded-2xl border border-line bg-white p-2" data-goal-panel="day" @if ($goalView !== 'day') hidden @endif>@include('segmentation._filters', ['filtersRoute' => 'exclusive-leads.index', 'oneCraAtATime' => true, 'rangeHint' => "Leads on the lists of every day in this range."])</div>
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
            <section aria-label="The day's goals" class="mb-3 overflow-hidden rounded-2xl border border-line bg-white">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5">
                    <h2 class="text-sm font-semibold">{{ $day->format('l, M j') }} <span class="font-normal text-muted">· {{ number_format($dayMetrics['listed']) }} {{ \Illuminate\Support\Str::plural('lead', $dayMetrics['listed']) }}{{ $leadDay ? ' from '.$leadDay->format('M j') : '' }}</span>
                        @if ($dayMetrics['is_history'])
                            <span class="ml-1 rounded-full bg-canvas px-2 py-0.5 text-xs font-semibold text-muted">History · leads she already had</span>
                        @endif
                    </h2>
                    <a href="{{ route('exclusive-leads.index', [...$kept, 'date' => $day->toDateString(), 'goals' => 'month']) }}#month-list-title" class="text-sm font-semibold text-gold-text hover:underline">See the whole month's list →</a>
                </div>
                {{-- One row of tiles, as the Segmentation Tracker's: each goal's figure in its chart colour, then the day's mix --}}
                <div class="grid sm:grid-cols-2 xl:grid-cols-[repeat(4,minmax(0,1fr))_minmax(0,1.6fr)]">
                    <dl class="contents">
                        @foreach ([
                            ['Leads worked', number_format($dayMetrics['worked']), '/ '.number_format($dayMetrics['listed']), $dayMetrics['left'] > 0 ? number_format($dayMetrics['left']).' left'.($day->isSameDay($today) ? ' for tomorrow' : '') : ($dayMetrics['listed'] > 0 ? 'All handled' : 'Nothing listed'), $dayMetrics['worked'], $dayMetrics['listed'], 'bg-brand-500'],
                            ['Repeat purchases', number_format($dayMetrics['repeat'] + $dayMetrics['retained']), '/ '.number_format($dayMetrics['repeat_goal']), number_format($dayMetrics['repeat']).' repeat · '.number_format($dayMetrics['retained']).' retained · goal '.$targets['repeat_percent'].'% of '.number_format($quota), $dayMetrics['repeat'] + $dayMetrics['retained'], $dayMetrics['repeat_goal'], 'bg-teal'],
                            ['Confirmed orders', number_format($dayMetrics['confirmed']), $dayMetrics['confirmed_goal'] > 0 ? '/ '.number_format($dayMetrics['confirmed_goal']).($day->isSameDay($today) ? ' today' : '') : null, ($dayMetrics['is_day_off'] ? 'Day off, no target · ' : '').'Month: '.number_format($actual['confirmed']).' of '.number_format($targets['confirmed_orders']), $dayMetrics['confirmed'], $dayMetrics['confirmed_goal'], 'bg-coral'],
                            ['AOV', $dayAov !== null ? '₱'.number_format($dayAov) : '—', '/ ₱'.number_format($targets['high_aov_min']), $dayAov === null ? 'No orders yet' : ($dayAov >= $targets['high_aov_min'] ? 'Meets ₱'.number_format($targets['high_aov_min']) : '₱'.number_format($targets['high_aov_min'] - $dayAov).' below ₱'.number_format($targets['high_aov_min'])), $dayAov ?? 0, $targets['high_aov_min'], 'bg-violet'],
                        ] as [$label, $value, $of, $note, $done, $goal, $bar])
                            <div class="border-b border-line px-4 py-3 xl:border-r xl:border-b-0">
                                <dt class="text-xs font-semibold text-ink">{{ $label }}</dt>
                                <dd @class(['font-display text-2xl font-bold tabular-nums', ['text-ink', 'text-teal-700', 'text-[#ea580c]', 'text-violet'][$loop->index]])>{{ $value }} @if ($of)<small class="text-sm font-semibold text-muted">{{ $of }}</small>@endif</dd>
                                <dd class="my-1 h-1.5 overflow-hidden rounded-full bg-line" aria-hidden="true"><span class="block h-full rounded-full {{ $bar }}" style="width: {{ $goal > 0 ? min(100, $done / $goal * 100) : 0 }}%"></span></dd>
                                <dd class="text-xs text-muted">{{ $note }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    <div class="px-4 py-3">
                        <p class="mb-1.5 text-xs font-semibold text-ink">Daily mix by priority</p>
                        @include('exclusive-leads._mix', ['mix' => $dayMetrics['mix']])
                        @if ($dayMetrics['pos'] > 0)
                            <p class="mt-1.5 text-xs text-muted">Plus {{ number_format($dayMetrics['pos']) }} of her own POS {{ \Illuminate\Support\Str::plural('sale', $dayMetrics['pos']) }}, not counted in the quota.</p>
                        @endif
                    </div>
                </div>
            </section>
            @endif
            </div>
            @endif

            {{-- The CRA's texts today: the same sending as Today's texts --}}
            @php($sendBar = $readOnly ? null : \App\Support\SmsSendBar::for(auth()->user(), $cra))
            @if ($sendBar)
                <div data-goal-panel="day" @if ($goalView !== 'day') hidden @endif>@include('segmentation._send-bar')</div>
            @endif

            @php($lockAssignee = true)
            @php($switch = $unprocessed && $processed ? ['unprocessed' => $unprocessed->total(), 'processed' => $processed->total()] : null)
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

    @if ($canManageSettings || $canSetLimits)
        @include('exclusive-leads._settings')
        <script>
            document.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => button.closest('dialog').close()));
        </script>
    @endif
</x-layouts.app>
