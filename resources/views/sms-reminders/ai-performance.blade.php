{{-- Exclusive Lead Tracker → AI Performance: what the texts, follow-ups and the AI agent did per CRA and per day (SmsAiPerformance). --}}
@php
    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null;
    $peso = fn (float $amount) => '₱'.number_format($amount);
    $usd = fn (float $amount) => '$'.number_format($amount, 2);
    $pct = fn (int $part, int $whole) => $whole ? round($part / $whole * 100).'%' : '—';
    $convPct = fn (int $part, int $whole) => $whole ? number_format($part / $whole * 100, 1).'%' : '—';
    $totals = $report['totals'];
    $range = $from->isSameDay($to) ? $from->format('M j, Y') : $from->format('M j').' – '.$to->format('M j, Y');
    $chartMax = max(1, $report['days']->max('texts'));
    $series = [['restock', 'Restock texts', '#ffc21a'], ['followUps', 'Follow-ups', '#14b8a6'], ['typed', 'Typed by the CRA', '#a3a3a3'], ['ai', 'AI answers', '#8b5cf6']];
    $cvrTotals = ['pancake' => $report['cvr']->sum('pancake'), 'texts' => $report['cvr']->sum('texts'), 'total' => $report['cvr']->sum('total'), 'tracker' => $report['cvr']->sum('tracker'), 'off' => $report['cvr']->sum('off')];
    $productTotals = ['qty' => $report['products']->sum('qty'), 'sales' => $report['products']->sum('sales')];
    $th = 'px-3 py-2 whitespace-nowrap';
    $td = 'px-3 py-2.5 whitespace-nowrap tabular-nums';
@endphp

<x-layouts.app title="AI Performance">
    <div class="space-y-4">
        @if ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'ai', 'allCras' => true, 'sub' => null])
        @else
            <header><h1 class="text-xl font-semibold">AI Performance</h1></header>
        @endif

        <form method="GET" action="{{ route('sms-reminders.ai-performance.index') }}" class="flex flex-wrap items-end gap-2">
            @foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month'] as $value => $label)
                <a href="{{ route('sms-reminders.ai-performance.index', [...array_filter(['cra' => request('cra')]), 'period' => $value]) }}"
                   @class(['inline-flex h-9 items-center rounded-full border px-3.5 text-xs font-semibold', 'border-ink bg-ink text-white' => $period === $value, 'border-[#d9d9d6] bg-white text-ink hover:border-ink' => $period !== $value])>{{ $label }}</a>
            @endforeach
            <label class="ml-2 grid gap-1 text-xs font-semibold">From
                <input type="date" name="from" value="{{ $from->toDateString() }}" class="{{ $control }}">
            </label>
            <label class="grid gap-1 text-xs font-semibold">To
                <input type="date" name="to" value="{{ $to->toDateString() }}" class="{{ $control }}">
            </label>
            {{-- On the Exclusive Lead Tracker its header picks the CRA (or All CRAs) --}}
            @if ($onExclusiveTracker)
                <input type="hidden" name="cra" value="{{ request('cra') }}">
            @elseif ($cras->isNotEmpty())
                <label class="grid gap-1 text-xs font-semibold">CRA
                    <select name="cra" class="{{ $control }}">
                        <option value="">All CRAs</option>
                        @foreach ($cras as $cra)
                            <option value="{{ $cra->id }}" @selected((int) $craId === $cra->id)>{{ $cra->displayName() }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button type="submit" class="h-9 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-black">Show</button>
        </form>
        <p class="text-xs leading-relaxed text-muted">What the restock texts, follow-ups and the AI agent did for each CRA. <b class="text-ink">Orders from texts</b> are the same as Orders Confirmed: made on the website (Create order) or marked reordered after a YES, within {{ \App\Services\SmsOrdersFromTexts::DAYS }} days of our text ({{ \App\Services\SmsOrdersFromTexts::WEBSITE_DAYS }} for a website order after a YES). Orders made straight in Pancake are not counted here, only in the CVR check at the bottom.</p>

        {{-- Tiles --}}
        <section aria-label="Totals, {{ $range }}" class="grid gap-2.5 sm:grid-cols-3 xl:grid-cols-7">
            <div class="flex flex-col gap-1 rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs">Texts sent</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($totals['texts']) }}</p><p class="text-xs text-muted">{{ number_format($totals['texts'] - $totals['ai']) }} by CRAs · {{ number_format($totals['ai']) }} by the AI</p></div>
            <div class="flex flex-col gap-1 rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs">Customers replied</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($totals['replied']) }}</p><p class="text-xs text-muted">{{ $pct($totals['replied'], $totals['texted']) }} of {{ number_format($totals['texted']) }} texted</p></div>
            <div class="flex flex-col gap-1 rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs">Said yes</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($totals['yes']) }}</p><p class="text-xs text-muted">{{ $pct($totals['yes'], $totals['replied']) }} of replies</p></div>
            <div class="flex flex-col gap-1 rounded-xl border border-brand-200 bg-brand-50 p-3.5 shadow-sm"><p class="text-xs">Orders from texts</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($totals['orders']) }}</p><p class="text-xs text-muted">{{ $peso($totals['sales']) }} · {{ $pct($totals['orders'], $totals['yes']) }} of yes</p></div>
            <div class="flex flex-col gap-1 rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs">AI cost</p><p class="text-2xl font-extrabold tabular-nums">{{ $usd($totals['cost']) }}</p><p class="text-xs text-muted">{{ number_format($totals['calls']) }} calls{{ $totals['orders'] ? ' · '.$usd($totals['cost'] / $totals['orders']).' per order' : '' }}</p></div>
            <div @class(['flex flex-col gap-1 rounded-xl border p-3.5 shadow-sm', 'border-coral/40 bg-coral/10' => $report['pendingCount'], 'border-line bg-white' => ! $report['pendingCount']])><p class="text-xs">Not catered yet</p><p @class(['text-2xl font-extrabold tabular-nums', 'text-coral-700' => $report['pendingCount']])>{{ number_format($report['pendingCount']) }}</p><p class="text-xs text-muted">{{ $report['pendingCount'] ? 'answered first at the next shift' : 'all caught up' }}</p></div>
            <div class="flex flex-col gap-1 rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs">CVR check</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($cvrTotals['total']) }} / {{ number_format($cvrTotals['tracker']) }}</p><p class="text-xs text-muted">our total vs CVR Tracker · {{ $cvrTotals['total'] === $cvrTotals['tracker'] ? 'matches' : abs($cvrTotals['total'] - $cvrTotals['tracker']).' off' }}</p></div>
        </section>

        {{-- Texted vs held back: what the texts really bring in (SmsHoldout) --}}
        @if ($holdout = $report['holdout'])
            <section aria-labelledby="holdout-title" class="flex flex-col gap-3 rounded-xl border border-line bg-white px-4 py-3.5 shadow-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="holdout-title" class="text-sm font-semibold">Do the texts bring in orders? Texted vs held back</h2>
                    <p class="text-xs text-muted">{{ $holdout['percent'] }}% of customers get no list text from {{ \Carbon\CarbonImmutable::parse($holdout['from'])->format('M j') }} to {{ \Carbon\CarbonImmutable::parse($holdout['until'])->format('M j') }}. Orders within {{ \App\Services\SmsOrdersFromTexts::DAYS }} days of their list day, any Pancake order.</p>
                </div>
                <div class="grid gap-2.5 sm:grid-cols-3">
                    @foreach (['texted' => 'Texted', 'held' => 'Held back (no text)'] as $sideKey => $sideLabel)
                        <div class="flex flex-col gap-1 rounded-lg border border-line p-3">
                            <p class="text-xs">{{ $sideLabel }}</p>
                            <p class="text-2xl font-extrabold tabular-nums">{{ number_format($holdout[$sideKey]['rate'], 2) }}%</p>
                            <p class="text-xs text-muted tabular-nums">{{ number_format($holdout[$sideKey]['ordered']) }} of {{ number_format($holdout[$sideKey]['customers']) }} customers ordered</p>
                        </div>
                    @endforeach
                    <div class="flex flex-col gap-1 rounded-lg bg-brand-500 p-3 text-ink">
                        <p class="text-xs font-semibold">What the texts add</p>
                        <p class="text-2xl font-extrabold tabular-nums">{{ $holdout['lift'] >= 0 ? '+' : '' }}{{ number_format($holdout['lift'], 2) }} pts</p>
                        <p class="text-xs">{{ $holdout['held']['customers'] < 300 ? 'Still a small group: read it as a first sign.' : 'Texted minus held back.' }}</p>
                    </div>
                </div>
                @if ($holdout['counting'] > 0)
                    <p class="text-xs text-muted tabular-nums">{{ number_format($holdout['counting']) }} more customers are still within their {{ \App\Services\SmsOrdersFromTexts::DAYS }} days and count once those are over.</p>
                @endif
            </section>
        @endif

        {{-- How fast customers waiting on their CRA were answered (HandOverClock) --}}
        @php($hand = $report['handOvers'])
        @if ($hand['total'] > 0)
            <section aria-labelledby="handovers-title" class="flex flex-col gap-3 rounded-xl border border-line bg-white px-4 py-3.5 shadow-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="handovers-title" class="text-sm font-semibold">Customers waiting on the CRA</h2>
                    <p class="text-xs text-muted">{{ number_format($hand['total']) }} YES and hand-overs from the AI, one per customer a day. Answered = a call of 10 s+, a typed text, Mark answered or an order; wait counted in her shift.</p>
                </div>
                <div class="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="flex flex-col gap-1 rounded-lg border border-line p-3"><p class="text-xs">Answered within {{ \App\Services\HandOverClock::teamMinutes() }} min</p><p class="text-2xl font-extrabold tabular-nums">{{ $pct($hand['withinHour'], $hand['total']) }}</p><p class="text-xs text-muted tabular-nums">{{ number_format($hand['withinHour']) }} of {{ number_format($hand['total']) }}</p></div>
                    <div class="flex flex-col gap-1 rounded-lg border border-line p-3"><p class="text-xs">Average wait</p><p class="text-2xl font-extrabold tabular-nums">{{ $hand['avgMinutes'] === null ? '—' : \App\Services\HandOverClock::label($hand['avgMinutes']) }}</p><p class="text-xs text-muted">of shift time, answered ones</p></div>
                    <div @class(['flex flex-col gap-1 rounded-lg border p-3', 'border-coral/40 bg-coral/10' => $hand['never'], 'border-line' => ! $hand['never']])><p class="text-xs">Never answered</p><p @class(['text-2xl font-extrabold tabular-nums', 'text-coral-700' => $hand['never']])>{{ number_format($hand['never']) }}</p><p class="text-xs text-muted">no call, text or order a day later</p></div>
                    <div class="flex flex-col gap-1 rounded-lg border border-line p-3"><p class="text-xs">Yes → order</p><p class="text-2xl font-extrabold tabular-nums">{{ $pct($hand['yesOrdered'], $hand['yes']) }}</p><p class="text-xs text-muted tabular-nums">{{ number_format($hand['yesOrdered']) }} of {{ number_format($hand['yes']) }} within {{ \App\Services\SmsOrdersFromTexts::DAYS }} days</p></div>
                </div>
            </section>
        @endif

        {{-- By CRA --}}
        <section aria-labelledby="by-cra" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <header class="flex flex-wrap items-baseline gap-2 px-4 py-3.5">
                <h2 id="by-cra" class="text-[0.9375rem] font-bold">By CRA · {{ $range }}</h2>
                @if ($cras->isNotEmpty())<span class="text-xs text-muted">Pick a CRA above to see only theirs. Click a name to open that CRA.</span>@endif
            </header>
            <div class="overflow-x-auto">
                <table class="w-full text-[0.8125rem]">
                    <thead class="border-b border-line bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr>
                            <th scope="col" class="{{ $th }}">CRA</th><th scope="col" class="{{ $th }}">AI agent</th><th scope="col" class="{{ $th }} text-right">Texts sent</th>
                            <th scope="col" class="{{ $th }} text-right">Customers texted</th><th scope="col" class="{{ $th }} text-right">Replied</th><th scope="col" class="{{ $th }} text-right">Yes</th>
                            <th scope="col" class="{{ $th }} text-right">Later</th><th scope="col" class="{{ $th }} text-right">Opted out</th><th scope="col" class="{{ $th }} text-right">AI calls</th>
                            <th scope="col" class="{{ $th }} text-right">AI cost</th><th scope="col" class="{{ $th }} text-right">Orders from texts</th><th scope="col" class="{{ $th }} text-right">Sales</th>
                            <th scope="col" class="{{ $th }} text-right">Text → order</th><th scope="col" class="{{ $th }} text-right">Not catered</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['cras'] as $row)
                            <tr class="border-b border-line">
                                <td class="{{ $td }} font-semibold">
                                    @if ($cras->isNotEmpty())<a class="hover:underline" href="{{ request()->fullUrlWithQuery(['cra' => $row['user']->id]) }}">{{ $row['user']->displayName() }}</a>@else{{ $row['user']->displayName() }}@endif
                                </td>
                                <td class="{{ $td }}">
                                    @if ($row['user']->sms_ai_enabled)<span class="rounded-full bg-[#e8f6ec] px-2 py-0.5 text-xs font-semibold text-[#15803d]">On</span>
                                    @else<span class="rounded-full border border-[#d9d9d6] px-2 py-px text-xs font-semibold text-muted">Off</span>@endif
                                </td>
                                <td class="{{ $td }} text-right">{{ number_format($row['texts']) }} <span class="text-xs text-muted">· AI {{ number_format($row['ai']) }}</span></td>
                                <td class="{{ $td }} text-right">{{ number_format($row['texted']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($row['replied']) }} <span class="text-xs text-muted">· {{ $pct($row['replied'], $row['texted']) }}</span></td>
                                <td class="{{ $td }} text-right">{{ number_format($row['yes']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($row['later']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($row['stop']) }}</td>
                                <td class="{{ $td }} text-right">{{ $row['calls'] ? number_format($row['calls']) : '—' }}</td>
                                <td class="{{ $td }} text-right">{{ $usd($row['cost']) }}</td>
                                <td class="{{ $td }} text-right font-bold">{{ number_format($row['orders']) }}</td>
                                <td class="{{ $td }} text-right">{{ $peso($row['sales']) }}</td>
                                <td class="{{ $td }} text-right">{{ $convPct($row['orders'], $row['texted']) }}</td>
                                <td class="{{ $td }} text-right">
                                    @if ($row['notCatered'])<span class="rounded-full bg-coral/15 px-2 py-0.5 font-bold text-coral-700">{{ $row['notCatered'] }}</span>@else<span class="text-muted">0</span>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="14" class="px-4 py-10 text-center text-sm text-muted">No texts in these days.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($report['cras']->count() > 1)
                        <tfoot class="font-bold">
                            <tr class="bg-ink text-white">
                                <td class="{{ $td }}">All CRAs</td><td class="{{ $td }}">{{ $totals['aiOn'] }} of {{ $report['cras']->count() }} on</td>
                                <td class="{{ $td }} text-right">{{ number_format($totals['texts']) }}</td><td class="{{ $td }} text-right">{{ number_format($totals['texted']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($totals['replied']) }} · {{ $pct($totals['replied'], $totals['texted']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($totals['yes']) }}</td><td class="{{ $td }} text-right">{{ number_format($totals['later']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($totals['stop']) }}</td><td class="{{ $td }} text-right">{{ number_format($totals['calls']) }}</td>
                                <td class="{{ $td }} text-right">{{ $usd($totals['cost']) }}</td><td class="{{ $td }} text-right">{{ number_format($totals['orders']) }}</td>
                                <td class="{{ $td }} text-right">{{ $peso($totals['sales']) }}</td><td class="{{ $td }} text-right">{{ $convPct($totals['orders'], $totals['texted']) }}</td>
                                <td class="{{ $td }} text-right">{{ $report['pendingCount'] }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="px-4 py-2.5 text-xs text-muted">Texts sent = restock texts + follow-ups + texts the CRA typed + the AI's answers (AI count shown). Customers count once each: Replied = customers who answered, % of customers texted; Yes, Later and Opted out = customers whose reply was read that way. Text → order = orders from texts ÷ customers texted. AI cost is what Claude charged for that CRA's replies (monthly limit {{ $usd($spendLimit) }}, Settings → SMS Reminders).</p>
        </section>

        {{-- Per day --}}
        <section aria-labelledby="per-day" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <header class="flex flex-wrap items-baseline gap-3.5 px-4 py-3.5">
                <h2 id="per-day" class="text-[0.9375rem] font-bold">Per day</h2>
                <span class="flex flex-wrap gap-3.5 text-xs">
                    @foreach ($series as [, $label, $color])
                        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-[3px]" style="background: {{ $color }}"></span>{{ $label }}</span>
                    @endforeach
                </span>
            </header>
            <div role="img" aria-label="Texts sent per day, {{ $range }}, stacked by restock texts, follow-ups, typed texts and AI answers"
                 class="grid h-56 items-end gap-1.5 border-b border-line px-6 sm:gap-3" style="grid-template-columns: repeat({{ $report['days']->count() }}, minmax(0, 1fr))">
                @foreach ($report['days'] as $day)
                    <div class="flex h-full flex-col items-center justify-end gap-1" title="{{ $day['date']->format('D, M j') }} · {{ number_format($day['texts']) }} texts">
                        @if ($report['days']->count() <= 31)<span class="text-[0.6875rem] font-bold tabular-nums">{{ $day['texts'] ?: '' }}</span>@endif
                        <div class="flex w-full max-w-12 flex-col overflow-hidden rounded-t-md">
                            @foreach (array_reverse($series) as [$key, , $color])
                                @if ($day[$key])<div style="height: {{ max(1, round($day[$key] / $chartMax * 180)) }}px; background: {{ $color }}"></div>@endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="max-h-[32rem] overflow-auto">
                <table class="w-full text-[0.8125rem]">
                    <thead class="sticky top-0 border-b border-line bg-canvas text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr>
                            <th scope="col" class="{{ $th }}">Day</th><th scope="col" class="{{ $th }} text-right">Restock</th><th scope="col" class="{{ $th }} text-right">Follow-ups</th>
                            <th scope="col" class="{{ $th }} text-right">Typed</th><th scope="col" class="{{ $th }} text-right">AI answers</th><th scope="col" class="{{ $th }} text-right">Total sent</th>
                            <th scope="col" class="{{ $th }} text-right">Replied</th><th scope="col" class="{{ $th }} text-right">Yes</th><th scope="col" class="{{ $th }} text-right">Opted out</th>
                            <th scope="col" class="{{ $th }} text-right">Orders from texts</th><th scope="col" class="{{ $th }} text-right">Sales</th><th scope="col" class="{{ $th }} text-right">AI cost</th>
                            <th scope="col" class="{{ $th }}">Not catered that day</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['days']->reverse() as $day)
                            <tr class="border-b border-line">
                                <td class="{{ $td }} font-semibold">{{ $day['date']->format('D, M j') }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($day['restock']) }}</td><td class="{{ $td }} text-right">{{ number_format($day['followUps']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($day['typed']) }}</td><td class="{{ $td }} text-right">{{ number_format($day['ai']) }}</td>
                                <td class="{{ $td }} text-right font-bold">{{ number_format($day['texts']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($day['replied']) }}</td><td class="{{ $td }} text-right">{{ number_format($day['yes']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($day['stop']) }}</td>
                                <td class="{{ $td }} text-right"><span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full bg-[#f97316]"></span>{{ number_format($day['orders']) }}</span></td>
                                <td class="{{ $td }} text-right">{{ $peso($day['sales']) }}</td><td class="{{ $td }} text-right">{{ $usd($day['cost']) }}</td>
                                <td class="{{ $td }}">
                                    @if (! $day['late'])<span class="text-muted">None</span>
                                    @elseif ($day['lateOpen'])<span class="rounded-full bg-coral/15 px-2 py-0.5 font-bold text-coral-700">{{ $day['late'] }} · {{ $day['lateOpen'] }} still open</span>
                                    @else<span class="text-muted">{{ $day['late'] }} · caught up</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Replies + Not catered --}}
        <div class="grid gap-4 lg:grid-cols-2">
            <section aria-labelledby="replies-title" class="flex flex-col gap-3 rounded-xl border border-line bg-white px-4 py-3.5 shadow-sm">
                <div>
                    <h2 id="replies-title" class="text-[0.9375rem] font-bold">How customers replied · {{ number_format($totals['replied']) }}</h2>
                    <span class="text-xs text-muted">Each customer's reply as the app read it. Click one to open those conversations.</span>
                </div>
                @php($replyMax = max(1, $report['replies']->max('customers')))
                @forelse ($report['replies'] as $reply)
                    <a href="{{ route('sms-reminders.conversations.index', array_filter(['cra' => $craId, 'show' => $reply['kind'] === \App\Models\SmsReply::YES ? 'reorder' : 'all'])) }}" class="grid grid-cols-[9.5rem_1fr_4.5rem] items-center gap-2.5 text-[0.8125rem] hover:opacity-80">
                        <span><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $reply['classes'] }}">{{ $reply['label'] }}</span></span>
                        <span class="h-2.5 overflow-hidden rounded-full bg-canvas"><span class="block h-full rounded-full" style="width: {{ round($reply['customers'] / $replyMax * 100) }}%; background: {{ match ($reply['kind']) { 'yes', 'ordered' => '#14b8a6', 'other' => '#8b5cf6', 'later', 'has_stock' => '#ffc21a', 'wrong_number' => '#f97316', default => '#9a9a96' } }}"></span></span>
                        <span class="text-right font-semibold tabular-nums">{{ number_format($reply['customers']) }} <span class="text-xs font-normal text-muted">{{ $pct($reply['customers'], $totals['replied']) }}</span></span>
                    </a>
                @empty
                    <p class="py-6 text-center text-sm text-muted">No replies in these days.</p>
                @endforelse
            </section>

            <section aria-labelledby="pending-title" class="flex flex-col overflow-hidden rounded-xl border border-line bg-white shadow-sm">
                <div class="flex flex-col gap-1 px-4 py-3.5">
                    <div class="flex items-center gap-2"><h2 id="pending-title" class="text-[0.9375rem] font-bold">Not catered yet · {{ number_format($report['pendingCount']) }}</h2><span class="rounded-full bg-coral/15 px-2 py-0.5 text-xs font-semibold text-coral-700">Now</span></div>
                    <span class="text-xs text-muted">Replies that came after the CRA's shift and still wait for an answer, and follow-ups that didn't go out on their day. The AI (or the CRA when the AI is off) answers these first when the next shift starts.</span>
                </div>
                <div class="max-h-[26rem] overflow-auto">
                    <table class="w-full text-[0.8125rem]">
                        <thead class="sticky top-0 border-y border-line bg-canvas text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                            <tr><th scope="col" class="{{ $th }}">Customer</th><th scope="col" class="{{ $th }}">CRA</th><th scope="col" class="{{ $th }}">What happened</th><th scope="col" class="{{ $th }}">Caught up</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($report['pending'] as $item)
                                <tr class="border-b border-line align-top">
                                    <td class="px-3 py-2.5"><div class="font-semibold">{{ $item['name'] ?: $item['phone'] }}</div><div class="text-xs text-muted">{{ $item['phone'] }}</div></td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">{{ $item['cra'] }}</td>
                                    <td class="min-w-52 px-3 py-2.5"><div>{{ $item['what'] }}</div><div class="text-xs text-muted">{{ $item['why'] }}</div></td>
                                    <td class="px-3 py-2.5"><span class="rounded-full border border-brand-200 bg-brand-50 px-2 py-0.5 text-xs font-semibold whitespace-nowrap">{{ $item['next'] }}</span></td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-4 py-8 text-center text-sm text-muted">Nothing waiting. Every reply and follow-up was caught up.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($report['pendingCount'] > $report['pending']->count())
                    <p class="border-t border-line px-4 py-2 text-xs text-muted">Showing the oldest {{ $report['pending']->count() }} of {{ number_format($report['pendingCount']) }}.</p>
                @endif
            </section>
        </div>

        {{-- Products --}}
        <section aria-labelledby="products-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <div class="px-4 py-3.5"><h2 id="products-title" class="text-[0.9375rem] font-bold">Products ordered from texts</h2><span class="text-xs text-muted">Customers whose order from a text had the product (canceled orders left out). Add-ons TSD processed are left out, as in the sales modules.</span></div>
            <div class="overflow-x-auto">
                <table class="w-full text-[0.8125rem]">
                    <thead class="border-y border-line bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr>
                            <th scope="col" class="{{ $th }}">Product</th><th scope="col" class="{{ $th }} text-right">Customers</th><th scope="col" class="{{ $th }} text-right">Quantity</th>
                            <th scope="col" class="{{ $th }} text-right">Sales</th><th scope="col" class="{{ $th }} text-right">AI-assisted</th><th scope="col" class="{{ $th }} text-right">Replied YES</th>
                            <th scope="col" class="{{ $th }} w-[30%]">Share of orders from texts</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['products'] as $product)
                            <tr class="border-b border-line">
                                <td class="{{ $td }} font-semibold">{{ $product['name'] }}</td><td class="{{ $td }} text-right">{{ number_format($product['customers']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($product['qty']) }}</td><td class="{{ $td }} text-right">{{ $peso($product['sales']) }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($product['ai']) }}</td><td class="{{ $td }} text-right">{{ number_format($product['yes']) }}</td>
                                <td class="{{ $td }}"><div class="flex items-center gap-2"><div class="h-2.5 flex-1 overflow-hidden rounded-full bg-canvas"><div class="h-full rounded-full bg-[#ffc21a]" style="width: {{ $product['share'] }}%"></div></div><span class="w-9 text-right text-xs text-muted">{{ $product['share'] }}%</span></div></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-sm text-muted">No orders from texts in these days.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($report['products']->isNotEmpty())
                        <tfoot class="font-bold">
                            <tr class="bg-ink text-white"><td class="{{ $td }}">All products</td><td class="{{ $td }} text-right">{{ number_format($totals['orders']) }} orders</td><td class="{{ $td }} text-right">{{ number_format($productTotals['qty']) }}</td><td class="{{ $td }} text-right">{{ $peso($productTotals['sales']) }}</td><td class="{{ $td }}"></td><td class="{{ $td }}"></td><td class="{{ $td }}"></td></tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </section>

        {{-- CVR check --}}
        <section aria-labelledby="cvr-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <div class="flex flex-col gap-1 px-4 py-3.5">
                <h2 id="cvr-title" class="text-[0.9375rem] font-bold">Check: orders vs CVR Tracker</h2>
                <span class="text-xs text-muted">Every order on the CRA's CVR Tracker in these days, split into orders from texts and orders made straight in Pancake. An order from a text that isn't on the CVR Tracker (untagged, or sold under another account) makes the total differ from the # of Orders.</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-[0.8125rem]">
                    <thead class="border-y border-line bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr>
                            <th scope="col" class="{{ $th }}">CRA</th><th scope="col" class="{{ $th }} text-right">Straight in Pancake</th><th scope="col" class="{{ $th }} text-right">From texts</th>
                            <th scope="col" class="{{ $th }} text-right">Total orders</th><th scope="col" class="{{ $th }} text-right">CVR Tracker</th><th scope="col" class="{{ $th }}">Check</th>
                            <th scope="col" class="{{ $th }} w-[26%]">Share from texts</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['cvr'] as $row)
                            @php($share = $row['total'] ? round($row['texts'] / $row['total'] * 100) : 0)
                            <tr @class(['border-b border-line align-top', 'bg-brand-50' => $row['off']])>
                                <td class="{{ $td }} font-semibold">{{ $row['user']->displayName() }}</td>
                                <td class="{{ $td }} text-right">{{ number_format($row['pancake']) }}</td><td class="{{ $td }} text-right">{{ number_format($row['texts']) }}</td>
                                <td class="{{ $td }} text-right font-bold">{{ number_format($row['total']) }}</td><td class="{{ $td }} text-right">{{ number_format($row['tracker']) }}</td>
                                <td class="px-3 py-2.5">
                                    @if (! $row['off'])
                                        <span class="rounded-full bg-[#e8f6ec] px-2 py-0.5 text-xs font-semibold whitespace-nowrap text-[#15803d]">✓ Matches</span>
                                    @else
                                        <details>
                                            <summary class="cursor-pointer list-none"><span class="rounded-full bg-coral/15 px-2 py-0.5 text-xs font-semibold whitespace-nowrap text-coral-700">{{ $row['off'] }} off · check</span></summary>
                                            <ul class="mt-2 space-y-1 text-xs">
                                                @foreach ($row['missing'] as $order)
                                                    <li>Order {{ $order['order_id'] }} · {{ $order['name'] ?: $order['number'] }} · {{ $order['ordered_at']->format('M j') }} <span class="text-muted">— from a text, not on the CVR Tracker</span></li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </td>
                                <td class="{{ $td }}"><div class="flex items-center gap-2"><div class="h-2.5 flex-1 overflow-hidden rounded-full bg-canvas"><div class="h-full rounded-full bg-[#14b8a6]" style="width: {{ $share }}%"></div></div><span class="w-9 text-right text-xs text-muted">{{ $share }}%</span></div></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-sm text-muted">No orders in these days.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($report['cvr']->count() > 1)
                        <tfoot class="font-bold">
                            <tr class="bg-ink text-white"><td class="{{ $td }}">All CRAs</td><td class="{{ $td }} text-right">{{ number_format($cvrTotals['pancake']) }}</td><td class="{{ $td }} text-right">{{ number_format($cvrTotals['texts']) }}</td><td class="{{ $td }} text-right">{{ number_format($cvrTotals['total']) }}</td><td class="{{ $td }} text-right">{{ number_format($cvrTotals['tracker']) }}</td><td class="{{ $td }}">{{ $cvrTotals['off'] ? $cvrTotals['off'].' off' : 'Matches' }}</td><td class="{{ $td }}">{{ $cvrTotals['total'] ? round($cvrTotals['texts'] / $cvrTotals['total'] * 100) : 0 }}%</td></tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="px-4 py-2.5 text-xs text-muted">A row that's off opens the orders behind the gap. Canceled orders are left out on both sides, as on the CVR Tracker.</p>
        </section>
    </div>
</x-layouts.app>
