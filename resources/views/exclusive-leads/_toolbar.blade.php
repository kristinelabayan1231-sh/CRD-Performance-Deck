{{-- The Exclusive Lead Tracker's toolbar, the same on each of its screens: the day (previous / next, a date picker and
     Today), search, and a Filters pop-up whose active filters show as chips you can remove. One GET form.
     Needs $bar: action (url), dayParam ('date' | 'day'), day (CarbonImmutable|null: null = not one day), today, min (?CarbonImmutable),
     dayLabel (?string, instead of the day, e.g. "All days"), dayNote (?string), searchName (?string), search (?string),
     placeholder, hidden (name => value kept), filters (?view: the pop-up's fields), filtersCount (int), chips (list of [label, remove url]),
     after (?view, e.g. the columns pop-up). --}}
@php
    $barDay = $bar['day'] ?? null;
    $barToday = $bar['today'];
    $dayParam = $bar['dayParam'] ?? 'date';
    $dayUrl = fn (\Carbon\CarbonImmutable $on) => request()->fullUrlWithQuery([$dayParam => $on->toDateString(), 'month' => null, 'from' => null, 'to' => null, 'view' => null, 'q' => null, 'page' => null, 'processed_page' => null, 'phone' => null]);
    $isTodayShown = $barDay && $barDay->isSameDay($barToday);
    $canPrev = $barDay && (! ($bar['min'] ?? null) || $barDay->gt($bar['min']));
    $arrow = 'grid size-10 shrink-0 place-items-center rounded-xl text-lg text-muted hover:bg-canvas hover:text-ink';
    $filtersCount = $bar['filtersCount'] ?? 0;
    $chips = $bar['chips'] ?? [];
@endphp
<form method="GET" action="{{ $bar['action'] }}" class="mb-3 flex shrink-0 flex-col gap-2" data-tracker-toolbar>
    <button type="submit" class="sr-only" tabindex="-1" aria-hidden="true"></button>
    @foreach ($bar['hidden'] ?? [] as $name => $value)
        @if ($value !== null && $value !== '')
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endif
    @endforeach
    <div class="flex flex-wrap items-center gap-2">
        {{-- The day --}}
        <div class="flex h-12 shrink-0 items-center gap-0.5 rounded-2xl border border-line bg-white px-1" role="group" aria-label="Day">
            @if ($canPrev)
                <a href="{{ $dayUrl($barDay->subDay()) }}" class="{{ $arrow }}" title="Previous day" aria-label="Previous day">‹</a>
            @else
                <span class="{{ $arrow }} opacity-40" aria-hidden="true">‹</span>
            @endif
            <label class="relative flex h-10 cursor-pointer items-center gap-2 rounded-xl bg-canvas px-3 text-sm font-semibold whitespace-nowrap hover:bg-line" title="Pick a day">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M3 10h18M8 3v4M16 3v4"/></svg>
                <span>{{ $bar['dayLabel'] ?? ($isTodayShown ? 'Today · ' : '').$barDay?->format('D, M j') }}</span>
                @if ($bar['dayNote'] ?? null)
                    <span class="text-xs font-normal text-muted" title="This page goes by the real date. Each day's leads come from the lead day paired with it.">{{ $bar['dayNote'] }}</span>
                @endif
                {{-- The native date picker over the label: picking a day opens it --}}
                <input type="date" value="{{ $barDay?->toDateString() }}" max="{{ $barToday->toDateString() }}" @if ($bar['min'] ?? null) min="{{ $bar['min']->toDateString() }}" @endif
                       aria-label="Pick a day" class="absolute inset-0 size-full cursor-pointer opacity-0"
                       onclick="try { this.showPicker(); } catch (e) {}"
                       onchange="if (this.value) window.location = @js($dayUrl($barToday)).replace(@js($barToday->toDateString()), this.value)">
            </label>
            @if ($barDay && $barDay->lt($barToday))
                <a href="{{ $dayUrl($barDay->addDay()) }}" class="{{ $arrow }}" title="Next day" aria-label="Next day">›</a>
                <a href="{{ $dayUrl($barToday) }}" class="flex h-10 items-center rounded-xl px-3 text-sm font-semibold hover:bg-canvas">Today</a>
            @else
                <span class="{{ $arrow }} opacity-40" aria-hidden="true">›</span>
                <span class="flex h-10 items-center px-3 text-sm font-semibold text-muted/60" aria-hidden="true">Today</span>
            @endif
        </div>

        {{-- Search (Enter to search) --}}
        @if ($bar['searchName'] ?? null)
            <label class="relative flex h-12 min-w-56 flex-1 items-center rounded-2xl border border-line bg-white focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-200">
                <span class="sr-only">Search</span>
                <svg class="pointer-events-none absolute left-4 size-4 text-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path stroke-linecap="round" d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="{{ $bar['searchName'] }}" value="{{ $bar['search'] ?? '' }}" placeholder="{{ $bar['placeholder'] ?? 'Search' }}" maxlength="100"
                       class="h-full w-full rounded-2xl border-0 bg-transparent pr-10 pl-11 text-sm focus:ring-0 focus:outline-none [&::-webkit-search-cancel-button]:hidden">
                @if ($bar['search'] ?? null)
                    <a href="{{ request()->fullUrlWithQuery([$bar['searchName'] => null, 'page' => null, 'processed_page' => null]) }}" title="Clear search" aria-label="Clear search"
                       class="absolute right-3 grid size-6 place-items-center rounded-full text-muted hover:bg-canvas hover:text-ink">×</a>
                @endif
            </label>
        @endif

        {{-- Filters --}}
        @if ($bar['filters'] ?? null)
            <details class="relative shrink-0" @if ($errors->has('from') || $errors->has('to')) open @endif>
                <summary @class(['flex h-12 cursor-pointer list-none items-center gap-2 rounded-2xl border bg-white px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden',
                                 'border-ink' => $filtersCount > 0, 'border-line hover:border-ink' => $filtersCount === 0])>
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M4 5h16l-6 8v6l-4-2v-4z"/></svg>
                    Filters
                    @if ($filtersCount)
                        <span class="grid size-5 place-items-center rounded-full bg-brand-500 text-xs font-bold text-ink tabular-nums">{{ $filtersCount }}</span>
                    @endif
                </summary>
                <div class="absolute right-0 z-30 mt-2 w-96 max-w-[calc(100vw-2rem)] rounded-2xl border border-line bg-white p-4 shadow-xl">
                    @include($bar['filters'])
                </div>
            </details>
        @endif

        @if ($bar['after'] ?? null)
            @include($bar['after'], ['pickerClass' => 'grid size-12 rounded-2xl border border-line bg-white text-muted hover:border-ink hover:text-ink'])
        @endif
    </div>

    @if ($chips)
        <div class="flex flex-wrap items-center gap-1.5" aria-label="Active filters">
            @foreach ($chips as [$chipLabel, $chipRemove])
                <span class="flex h-8 items-center gap-1.5 rounded-full bg-ink pr-1 pl-3 text-xs font-semibold text-white">
                    {{ $chipLabel }}
                    <a href="{{ $chipRemove }}" aria-label="Remove {{ $chipLabel }}" class="grid size-6 place-items-center rounded-full text-sm hover:bg-white/15">×</a>
                </span>
            @endforeach
        </div>
    @endif
</form>
