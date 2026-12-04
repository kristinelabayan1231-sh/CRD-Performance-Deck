@php
    $query = fn (array $extra) => route('customers.churn', array_filter([...$filters, ...$extra], fn ($v) => $v !== null && $v !== ''));
    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $status = $filters['status'];
    $date = fn (?string $day) => $day ? \Carbon\CarbonImmutable::parse($day)->format('M j, Y') : '—';
    $deadlines = $range->custom
        ? ($range->from->equalTo($range->to) ? $range->from->format('M j, Y') : $range->from->format('M j').' – '.$range->to->format('M j, Y'))
        : $range->month->format('F Y').($range->month->isSameMonth($today) ? ' (to date)' : '');
    $privacy = app(\App\Support\CustomerPrivacy::class);
    $extra = ['due' => 'Ran out → reorder by', 'back' => 'Came back with', 'reactivation' => 'Last ordered', 'lost' => 'Last ordered'][$status];
@endphp

<x-layouts.app title="Customer Churn">
    <div class="space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Customer churn <span class="page-sub text-sm font-normal text-muted">reorder deadline {{ $deadlines }}</span></h1>
                <p class="text-xs text-muted">Customers delivered in earlier months who ran out, and whose {{ $graceDays }} days to reorder ended in these dates. Same numbers as the dashboard's churn rate. Click a customer to see their order history.</p>
            </div>

            {{-- Same month / From–To dates as the dashboard --}}
            <form method="GET" action="{{ route('customers.churn') }}" class="flex flex-wrap items-center gap-2" aria-label="Churn month and dates">
                <input type="hidden" name="status" value="{{ $status }}">
                <input type="hidden" name="list" value="{{ $filters['list'] }}">
                @foreach (['search', 'show'] as $kept)
                    @if (filled($filters[$kept] ?? null))
                        <input type="hidden" name="{{ $kept }}" value="{{ $filters[$kept] }}">
                    @endif
                @endforeach
                <label>
                    <span class="sr-only">Month</span>
                    <select name="month" onchange="this.form.from.value = ''; this.form.to.value = ''; this.form.submit()"
                            @class([$control, 'font-semibold', 'border-brand-500 ring-2 ring-brand-200' => ! $range->custom])>
                        @for ($m = 1; $m <= 12; $m++)
                            @php($option = $today->setDate($today->year, $m, 1))
                            <option value="{{ $option->format('Y-m') }}" @selected(! $range->custom && $range->month->isSameMonth($option)) @disabled($option->greaterThan($today))>{{ $option->format('F') }}</option>
                        @endfor
                        @if ($range->custom)
                            <option value="" selected disabled>Custom dates</option>
                        @endif
                    </select>
                </label>
                <div class="flex items-center gap-1.5">
                    <input type="date" name="from" value="{{ $range->custom ? $range->from->toDateString() : '' }}" max="{{ $today->toDateString() }}" aria-label="From"
                           onchange="this.form.month.value = ''; this.form.submit()" @class([$control, 'border-brand-500 ring-2 ring-brand-200' => $range->custom])>
                    <span class="text-sm text-muted">to</span>
                    <input type="date" name="to" value="{{ $range->custom ? $range->to->toDateString() : '' }}" max="{{ $today->toDateString() }}" aria-label="To"
                           onchange="this.form.month.value = ''; this.form.submit()" @class([$control, 'border-brand-500 ring-2 ring-brand-200' => $range->custom])>
                </div>
                <noscript><button type="submit" class="h-9 rounded-lg bg-brand-600 px-3 text-xs font-semibold text-white">Apply</button></noscript>
            </form>
        </header>
        @include('customers._tabs')

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        {{-- Tiles filter the list; the one in use sits raised with a "Showing" pill --}}
        <section aria-label="Churn counts" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['due', 'Due to reorder', $counts['due'], 'from-[#4f5563] to-[#343a40]', "Their {$graceDays} days to reorder ended in these dates"],
                ['back', 'Came back in time', $counts['back'], 'from-[#0e8f7c] to-[#0b6b5d]', 'A Pancake order (not canceled) or a new delivery in time'],
                ['reactivation', 'For reactivation', $counts['reactivation'], 'from-[#d99a0b] to-[#a8740a]', 'No order in time, and no CRA has reached out yet (or they ordered later or are on Reserve)'],
                ['lost', 'Churned', $counts['lost'], 'from-[#e05a5f] to-[#c4484c]', 'A CRA reached out at least once, no order since, not bought or Reserve'],
            ] as [$key, $label, $value, $gradient, $hint])
                <a href="{{ $query(['status' => $key, 'page' => null]) }}" title="{{ $hint }}. Click to filter." @if ($status === $key) aria-current="true" @endif
                   @class(['relative flex flex-col gap-0.5 overflow-hidden rounded-xl bg-gradient-to-br p-4 text-white transition', $gradient, '-translate-y-1.5 shadow-xl' => $status === $key, 'shadow-sm hover:-translate-y-0.5 hover:shadow-lg' => $status !== $key])>
                    <span aria-hidden="true" class="absolute -top-6 -right-6 size-20 rounded-full bg-white/15"></span>
                    <span class="relative flex items-center justify-between text-[0.6875rem] font-semibold tracking-wide uppercase">
                        {{ $label }}
                        @if ($status === $key)
                            <span class="rounded-full bg-white px-1.5 text-[0.625rem] text-ink normal-case">Showing</span>
                        @endif
                    </span>
                    <span class="relative text-2xl font-bold tabular-nums">{{ number_format($value) }}</span>
                    <span class="relative text-xs text-white/90">
                        {{ $key === 'due' ? $hint : ($counts['due'] ? number_format($value / $counts['due'] * 100, 2).'% of due' : '—') }}
                    </span>
                </a>
            @endforeach
        </section>

        <x-customer-list-filters :action="route('customers.churn')" :filters="$filters"
                                 :hidden="Arr::only($filters, ['month', 'from', 'to', 'status', 'list'])"
                                 :clear-url="$query(['search' => null, 'show' => null, 'page' => null])" />

        <x-panel :title="\App\Services\ChurnCustomerList::STATUSES[$status]" icon="users" title-id="churn-list-title" body-class="p-0">
            <x-slot:badges>
                <span class="rounded-full bg-white px-2 py-0.5 text-xs font-bold text-brand-700 tabular-nums shadow-sm">{{ number_format($customers->total()) }}</span>
            </x-slot:badges>
            <x-slot:actions>
                {{-- Overall, or only the CRD or FSD list (as in the dashboard's three tiles) --}}
                <nav class="flex overflow-hidden rounded-lg border border-line bg-white" aria-label="Team">
                    @foreach (\App\Services\ChurnCustomerList::LISTS as $key => $label)
                        <a href="{{ $query(['list' => $key, 'page' => null]) }}" @if ($filters['list'] === $key) aria-current="true" @endif
                           @class(['px-3 py-1.5 font-semibold', 'bg-brand-600 text-white' => $filters['list'] === $key, 'text-muted hover:text-brand-600' => $filters['list'] !== $key])>{{ $label }}</a>
                    @endforeach
                </nav>
            </x-slot:actions>

            @if ($customers->isEmpty())
                <p class="px-4 py-10 text-center text-sm text-muted">{{ filled($filters['search'] ?? null) || ($filters['show'] ?? 'all') !== 'all' ? 'No customers match.' : 'No customers here for these dates.' }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[60rem] text-left text-sm">
                        <thead class="bg-[#f7f4f8] text-xs tracking-wide text-muted uppercase">
                            <tr>
                                <th class="px-4 py-3 font-semibold">Customer name</th>
                                <th class="px-4 py-3 font-semibold">Products ordered</th>
                                <th class="px-4 py-3 text-right font-semibold">Total spent</th>
                                <th class="px-4 py-3 font-semibold">CRD / FSD</th>
                                <th class="px-4 py-3 font-semibold">{{ $extra }}</th>
                                @if (in_array($status, ['reactivation', 'lost'], true))
                                    <th class="px-4 py-3 font-semibold">Why no reorder (tracker)</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($customers as $customer)
                                @php($shownName = $privacy->name($customer['name'], $customer['phone_key']))
                                <tr tabindex="0" role="button" aria-label="Order history of {{ $shownName }}"
                                    data-customer-url="{{ route('customers.churn.history', ['phoneKey' => $customer['phone_key'], ...Arr::only($customer, ['order_id', 'team', 'delivered', 'ran_out', 'deadline']), 'churned' => $customer['churned'] ? 1 : null]) }}"
                                    @class(['cursor-pointer align-top hover:bg-brand-50/60 focus:bg-brand-50 focus:outline-none', 'bg-[#fbf1d6]' => $customer['high_value']['vip'] ?? false, 'bg-brand-50' => ! ($customer['high_value']['vip'] ?? false) && ($customer['high_value']['high_aov'] ?? false)])>
                                    <td class="px-4 py-3">
                                        <a href="{{ route('customers.index', ['search' => $customer['phone_key']]) }}" class="font-medium hover:text-brand-600 hover:underline"
                                           title="Open in the Customer Database">{{ $shownName }}</a>
                                        @include('customers._value-pill', ['flags' => $customer['high_value'], 'buyerType' => $buyerTypes[(string) $customer['phone_key']] ?? null])
                                        <span class="block text-xs text-muted tabular-nums">{{ $privacy->phone($customer['phone']) }}</span>
                                        @if ($status === 'due' && $customer['back'])
                                            <span class="mt-1 inline-block rounded-full bg-teal/15 px-2 py-0.5 text-[0.6875rem] font-semibold text-teal-700">Came back</span>
                                        @elseif (! $customer['back'])
                                            <span class="mt-1 flex flex-wrap gap-1">
                                                @if ($customer['churned'])
                                                    <span class="rounded-full bg-coral/15 px-2 py-0.5 text-[0.6875rem] font-semibold text-coral-700">Churned</span>
                                                @else
                                                    <span class="rounded-full bg-[#fff1d6] px-2 py-0.5 text-[0.6875rem] font-semibold text-[#8a5a00]">For reactivation</span>
                                                @endif
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="flex flex-wrap gap-1">
                                            @foreach ($customer['products'] as $product)
                                                <span class="rounded-full bg-canvas px-2 py-0.5 text-xs">{{ $product }}</span>
                                            @endforeach
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums">₱{{ number_format($customer['total_spent'], 2) }}</td>
                                    <td class="px-4 py-3">
                                        <span @class(['rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold', 'bg-brand-100 text-brand-700' => $customer['team'] === 'crd', 'bg-sky/20 text-[#156c8c]' => $customer['team'] === 'fsd'])>{{ strtoupper($customer['team']) }}</span>
                                        <span class="mt-1 block text-xs text-muted">Delivered {{ $date($customer['delivered']) }}</span>
                                    </td>
                                    <td class="px-4 py-3 tabular-nums">
                                        @if ($status === 'due')
                                            {{ $date($customer['ran_out']) }} → <span class="font-semibold">{{ $date($customer['deadline']) }}</span>
                                        @elseif ($status === 'back')
                                            <span class="font-semibold">{{ $customer['back']['source'] === 'order' ? 'Order' : 'Delivery' }} {{ $customer['back']['order_id'] }}</span>
                                            <span class="block text-xs text-muted">{{ $date($customer['back']['date']) }} · deadline {{ $date($customer['deadline']) }}</span>
                                        @else
                                            <span class="font-semibold">{{ $date($customer['last_order']['date']) }}</span>
                                            <span class="block text-xs text-muted">{{ $customer['last_order']['source'] === 'order' ? 'Order' : 'Delivery' }} {{ $customer['last_order']['order_id'] }}{{ $customer['last_order']['date'] > $customer['deadline'] ? ' · after the deadline' : '' }}</span>
                                        @endif
                                    </td>
                                    @if (in_array($status, ['reactivation', 'lost'], true))
                                        <td class="px-4 py-3 text-xs">
                                            @if ($lead = $customer['lead'])
                                                @if ($lead['feedback'] || $lead['status'])
                                                    <span class="font-semibold text-ink">{{ $lead['feedback'] ?? $lead['status'] }}</span>
                                                    @if ($lead['feedback'] && $lead['status'])
                                                        <span class="text-muted">· {{ $lead['status'] }}</span>
                                                    @endif
                                                    <span class="block text-muted">{{ collect([$lead['tag'], $lead['contacted'] ? 'contacted '.$date($lead['contacted']) : null])->filter()->join(' · ') }}</span>
                                                    @if ($lead['notes'])
                                                        <span class="mt-0.5 block text-muted italic" title="{{ $lead['notes'] }}">“{{ Str::limit($lead['notes'], 80) }}”</span>
                                                    @endif
                                                @else
                                                    <span class="text-muted">Lead not worked yet</span>
                                                @endif
                                            @else
                                                <span class="text-muted">No tracker lead</span>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($customers->hasPages())
                    <div class="border-t border-line px-4 py-3">{{ $customers->links() }}</div>
                @endif
            @endif
        </x-panel>

        @include('customers._dialog', ['title' => 'Order history'])

        <details class="rounded-xl bg-white p-4 text-sm shadow-sm">
            <summary class="cursor-pointer font-semibold">How the numbers are worked out</summary>
            <dl class="mt-3 grid gap-x-6 gap-y-2 text-muted sm:grid-cols-2">
                <div><dt class="font-semibold text-ink">Due to reorder</dt><dd>A delivered customer runs out on delivered date + qty × consumption days − 1, then has {{ $graceDays }} days to order again. Due = customers whose {{ $graceDays }} days ended in the dates picked, by their latest such delivery.</dd></div>
                <div><dt class="font-semibold text-ink">Came back · For reactivation · Churned</dt><dd>Came back = a Pancake order (not canceled) or a new delivery after that delivery and by the deadline; the first one is shown. Churned = a CRA reached out at least once on their lead from that delivery on (a contact date, a status a CRA set, or a logged attempt), with no order since, and the lead isn't marked as bought or Reserve. For reactivation = everyone else due.</dd></div>
                <div><dt class="font-semibold text-ink">CRD / FSD / Overall</dt><dd>CRD = the CRD-delivered list; FSD = FSD deliveries whose qty is known from Pancake; Overall counts a customer on both lists once, by their latest delivery.</dd></div>
                <div><dt class="font-semibold text-ink">Last ordered</dt><dd>The customer's latest order or delivery since: the delivery judged if nothing came after, or a later one placed after the deadline.</dd></div>
                <div><dt class="font-semibold text-ink">Order history · For reactivation</dt><dd>Click a customer to see every Pancake order and delivery on their numbers, who handled each (seller, CRD or FSD), and their reorder window shaded.</dd></div>
                <div><dt class="font-semibold text-ink">Why no reorder</dt><dd>What the CRA recorded on the customer's latest Segmentation Tracker lead from that delivery on: Customer's feedback, status, tag, contact date and notes.</dd></div>
                <div><dt class="font-semibold text-ink">Products ordered · Total spent</dt><dd>Every product delivered to the customer since the Customer Database's first day, and the Pancake totals of all their delivered orders, FSD and CRA-handled (the Customer Database's total spent counts CRA-handled orders only).</dd></div>
            </dl>
        </details>
    </div>
</x-layouts.app>
