{{-- Exclusive Lead Tracker → Orders Confirmed: orders customers made within 7 days after our texts (30 for a website order after a yes), by the day they ordered. --}}
@php
    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null;
    $base = array_filter(['cra' => request('cra'), 'sort' => $sort !== 'newest' ? $sort : null, 'period' => $period, 'from' => $period ? null : $from->toDateString(), 'to' => $period ? null : $to->toDateString()]);
    $peso = fn (float $amount) => '₱'.number_format($amount);
    $pct = fn (int $part) => $counts['all'] ? round($part / $counts['all'] * 100) : 0;
    $sourceClasses = ['ai' => 'bg-brand-500 text-ink', 'reply' => 'bg-teal/15 text-teal-700', 'created' => 'bg-canvas text-ink'];
    $later = function ($from, $to) {
        $minutes = (int) $from->diffInMinutes($to);

        return match (true) {
            $minutes < 60 => $minutes.' min later',
            $from->isSameDay($to) => 'same day',
            $minutes < 2880 => 'next day',
            default => (int) floor($minutes / 1440).' days later',
        };
    };
@endphp

<x-layouts.app title="Orders Confirmed">
    <div class="space-y-4">
        @if ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'confirmed', 'allCras' => true, 'sub' => null])
        @else
            <header><h1 class="text-xl font-semibold">Orders Confirmed</h1></header>
        @endif

        <form method="GET" action="{{ route('sms-reminders.orders-confirmed.index') }}" class="flex flex-wrap items-end gap-2 border-b border-line pb-3">
            @foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month'] as $value => $label)
                <a href="{{ route('sms-reminders.orders-confirmed.index', [...array_filter(['cra' => request('cra'), 'sort' => $sort !== 'newest' ? $sort : null]), 'period' => $value]) }}"
                   @class(['inline-flex h-9 items-center rounded-full border px-3.5 text-xs font-semibold', 'border-ink bg-ink text-white' => $period === $value, 'border-[#d9d9d6] bg-white text-ink hover:border-ink' => $period !== $value])>{{ $label }}</a>
            @endforeach
            <label class="grid gap-1 text-xs font-semibold">From
                <input type="date" name="from" value="{{ $from->toDateString() }}" class="{{ $control }}">
            </label>
            <label class="grid gap-1 text-xs font-semibold">To
                <input type="date" name="to" value="{{ $to->toDateString() }}" class="{{ $control }}">
            </label>
            <label class="grid gap-1 text-xs font-semibold">Sort
                <select name="sort" class="{{ $control }}">
                    <option value="newest" @selected($sort === 'newest')>Newest date first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest date first</option>
                </select>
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
            <p class="basis-full text-xs text-muted">Orders within {{ \App\Services\SmsOrdersFromTexts::DAYS }} days of our text that were made here with Create order, or made in Pancake for a customer who said yes and was marked reordered here. A Create order for a customer who said yes counts up to {{ \App\Services\SmsOrdersFromTexts::WEBSITE_DAYS }} days after the text. Other orders made straight in Pancake aren't counted. Canceled orders stay in the list and their own count, but not in the ₱ sales.</p>
        </form>

        <section aria-label="Orders from texts, {{ $from->format('M j') }} to {{ $to->format('M j, Y') }}" class="grid gap-3 sm:grid-cols-3 xl:grid-cols-7">
            <div class="rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs text-muted">Orders from texts</p><p class="text-2xl font-extrabold tabular-nums">{{ number_format($counts['all']) }}</p><p class="text-xs">{{ $peso($sales) }} sales{{ $counts['all'] - $counts['canceled'] ? ' · avg '.$peso($sales / max(1, $counts['all'] - $counts['canceled'])) : '' }}</p></div>
            <div class="rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs text-muted">Replied YES</p><p class="text-2xl font-extrabold tabular-nums">{{ $counts['reply'] }}</p><p class="text-xs text-muted">{{ $pct($counts['reply']) }}% of orders</p></div>
            <div class="rounded-xl border border-brand-200 bg-brand-50 p-3.5 shadow-sm"><p class="text-xs text-muted">AI-assisted</p><p class="text-2xl font-extrabold tabular-nums">{{ $counts['ai'] }}</p><p class="text-xs text-muted">confirmed by text, then called</p></div>
            <div class="rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs text-muted">Made on the website</p><p class="text-2xl font-extrabold tabular-nums">{{ $counts['website'] }}</p><p class="text-xs text-muted">Create order · {{ $counts['pancake'] }} in Pancake</p></div>
            <div class="rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs text-muted">Reply → order</p><p class="text-2xl font-extrabold tabular-nums">{{ $replyToOrderDays === null ? '—' : $replyToOrderDays.' days' }}</p><p class="text-xs text-muted">on average</p></div>
            <div class="rounded-xl border border-line bg-white p-3.5 shadow-sm"><p class="text-xs text-muted">With a TSD add-on</p><p class="text-2xl font-extrabold tabular-nums">{{ $counts['tsd'] }}</p><p class="text-xs text-muted">upsold on the call</p></div>
            <div class="rounded-xl border border-coral/40 bg-coral/10 p-3.5 shadow-sm"><p class="text-xs text-muted">Canceled</p><p class="text-2xl font-extrabold text-coral-700 tabular-nums">{{ $counts['canceled'] }}</p><p class="text-xs">{{ $peso($canceledAmount) }} · {{ $pct($counts['canceled']) }}% of orders</p></div>
        </section>

        <section aria-labelledby="confirmed-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <header class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                <div>
                    <h2 id="confirmed-title" class="text-sm font-semibold">Orders confirmed · {{ $from->format('M j') }} – {{ $to->format('M j, Y') }}</h2>
                    <p class="text-xs text-muted">Grouped by the day they ordered, {{ $sort === 'oldest' ? 'oldest' : 'newest' }} day first.</p>
                </div>
                <nav aria-label="Show" class="flex flex-wrap gap-1.5">
                    @foreach ([null => 'All · '.$counts['all'], 'reply' => 'Replied YES · '.$counts['reply'], 'ai' => 'AI-assisted · '.$counts['ai'], 'website' => 'Made on the website · '.$counts['website'], 'pancake' => 'Made in Pancake · '.$counts['pancake'], 'canceled' => 'Canceled · '.$counts['canceled']] as $value => $label)
                        <a href="{{ route('sms-reminders.orders-confirmed.index', [...$base, 'show' => $value ?: null]) }}" @if ($show === ($value ?: null)) aria-current="true" @endif
                           @class(['inline-flex h-7 items-center rounded-full border px-3 text-xs font-semibold', 'border-ink bg-ink text-white' => $show === ($value ?: null),
                               'border-coral/40 text-coral-700 hover:border-coral' => $value === 'canceled' && $show !== 'canceled', 'border-[#d9d9d6] text-ink hover:border-ink' => $value !== 'canceled' && $show !== ($value ?: null)])>{{ $label }}</a>
                    @endforeach
                </nav>
            </header>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[72rem] text-sm">
                    <thead class="bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr>
                            <th scope="col" class="px-3 py-2">Customer</th><th scope="col" class="px-3 py-2">From</th><th scope="col" class="px-3 py-2">Texted / replied</th>
                            <th scope="col" class="px-3 py-2">Ordered</th><th scope="col" class="px-3 py-2">Order</th><th scope="col" class="px-3 py-2 text-right">Amount</th>
                            <th scope="col" class="px-3 py-2">Made via</th><th scope="col" class="px-3 py-2">CRA</th><th scope="col" class="px-3 py-2">Status</th>
                        </tr>
                    </thead>
                    @forelse ($days as $day => $rows)
                        <tbody>
                            <tr><th colspan="9" scope="colgroup" class="border-t border-line bg-canvas/50 px-3 py-1.5 text-left text-xs font-bold">
                                {{ \Carbon\CarbonImmutable::parse($day)->format('D, M j') }} · {{ $rows->count() }} {{ \Illuminate\Support\Str::plural('order', $rows->count()) }} · {{ $peso($rows->where('canceled', false)->sum('amount')) }}
                                @if ($rows->where('canceled', true)->isNotEmpty())<span class="font-semibold text-coral-700"> · {{ $rows->where('canceled', true)->count() }} canceled</span>@endif
                            </th></tr>
                            @foreach ($rows as $row)
                                <tr @class(['border-t border-line align-top', 'bg-coral/5' => $row['canceled']])>
                                    <td class="px-3 py-2.5"><a class="font-semibold hover:underline" href="{{ route('sms-reminders.conversations.index', ['phone' => $row['phone_key'], 'show' => 'all']) }}">{{ $row['name'] ?: $row['number'] }}</a><div class="text-xs text-muted">{{ $row['number'] }}</div></td>
                                    <td class="px-3 py-2.5"><span class="rounded-md px-1.5 py-px text-[0.6875rem] font-semibold whitespace-nowrap {{ $sourceClasses[$row['source']] }}">{{ \App\Services\SmsOrdersFromTexts::SOURCES[$row['source']] }}</span></td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        @if ($row['replied_at'])
                                            {{ $row['replied_at']->format('M j, g:i A') }}<div class="text-xs text-muted">"{{ \Illuminate\Support\Str::limit((string) $row['reply'], 40) }}"</div>
                                        @else
                                            {{ $row['texted_at']->format('M j, g:i A') }}<div class="text-xs text-muted">{{ $row['text_label'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">{{ $row['ordered_at']->format('M j, g:i A') }}<div class="text-xs text-muted">{{ $later($row['replied_at'] ?? $row['texted_at'], $row['ordered_at']) }}</div></td>
                                    <td class="px-3 py-2.5">{{ $row['items'] ?: '—' }}@if ($row['tsd'])<div><span class="rounded-md bg-teal/15 px-1.5 py-px text-[0.6875rem] font-semibold text-teal-700">+ TSD add-on</span></div>@endif</td>
                                    <td @class(['px-3 py-2.5 text-right font-semibold tabular-nums', 'text-coral-700 line-through' => $row['canceled']])>{{ $peso($row['amount']) }}</td>
                                    <td class="px-3 py-2.5 whitespace-nowrap">{{ $row['made_here'] ? 'Website (Create order)' : 'Pancake (marked reordered)' }}</td>
                                    <td class="px-3 py-2.5">{{ $row['cra'] ?? '—' }}</td>
                                    <td class="px-3 py-2.5"><span @class(['rounded-md px-1.5 py-px text-[0.6875rem] font-semibold whitespace-nowrap', 'bg-coral/15 text-coral-700' => $row['canceled'], 'bg-canvas text-ink' => ! $row['canceled']])>{{ $row['canceled'] ? 'Canceled' : ($row['status'] ?: 'New') }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    @empty
                        <tbody><tr><td colspan="9" class="px-4 py-10 text-center text-sm text-muted">No orders from texts in these days.</td></tr></tbody>
                    @endforelse
                </table>
            </div>
            <p class="border-t border-line px-4 py-2.5 text-xs text-muted">Amounts are the sale as Shecom counts it (items at their price, TSD add-ons on the order included, no shipping fee).</p>
        </section>
    </div>
</x-layouts.app>
