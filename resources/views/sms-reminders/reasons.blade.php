{{-- Conversations → Reasons: why customers said they won't order (saved by the AI follow-up agent), for a month. --}}
@php
    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null;
    $labels = \App\Models\SmsDeclineReason::CATEGORIES;
    $most = max(1, (int) $byCategory->max());
    $tz = config('segmentation.timezone');
@endphp

<x-layouts.app title="Reasons for not ordering">
    <div class="space-y-4">
        @if ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'conversations', 'sub' => 'reasons', 'allCras' => true, 'counts' => []])
        @else
            <header>
                <h1 class="text-xl font-semibold">Reasons for not ordering</h1>
            </header>
        @endif

        <form method="GET" action="{{ route('sms-reminders.reasons.index') }}" class="flex flex-wrap items-end gap-2">
            <label class="grid gap-1 text-xs font-semibold">Month
                <input type="month" name="month" value="{{ $month->format('Y-m') }}" class="{{ $control }}">
            </label>
            <label class="grid gap-1 text-xs font-semibold">Product
                <select name="product" class="{{ $control }}">
                    <option value="">All products</option>
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}" @selected((int) $productId === $product->id)>{{ $product->name }}</option>
                    @endforeach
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
            <p class="basis-full text-xs text-muted">Every "no" the AI hears is saved with a category and the customer's own words; when they don't say why, the AI asks once.</p>
        </form>

        <div class="grid gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
            <section aria-labelledby="why-title" class="rounded-xl border border-line bg-white p-4 shadow-sm">
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="why-title" class="text-base font-semibold">Why customers didn't order · {{ $month->format('F Y') }}</h2>
                    <span class="text-xs text-muted tabular-nums">{{ number_format($total) }} answers · {{ number_format($customers) }} customers</span>
                </div>
                @if ($byCategory->isEmpty())
                    <p class="py-6 text-center text-sm text-muted">No reasons saved this month.</p>
                @else
                    <ul class="grid gap-2">
                        @foreach ($byCategory as $category => $count)
                            <li class="grid grid-cols-[10rem_minmax(0,1fr)_2.5rem] items-center gap-3 text-sm">
                                <span>{{ $labels[$category] ?? 'Other' }}</span>
                                <span class="h-3.5 rounded-r bg-brand-500" style="width: {{ round($count / $most * 100) }}%" aria-hidden="true"></span>
                                <span class="text-right font-semibold tabular-nums">{{ $count }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section aria-labelledby="product-title" class="rounded-xl border border-line bg-white p-4 shadow-sm">
                <h2 id="product-title" class="mb-3 text-base font-semibold">Top reason per product</h2>
                @if ($byProduct->isEmpty())
                    <p class="py-6 text-center text-sm text-muted">Nothing yet.</p>
                @else
                    <table class="w-full text-sm">
                        <thead class="text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                            <tr><th scope="col" class="py-1.5">Product</th><th scope="col" class="py-1.5">Top reason</th><th scope="col" class="py-1.5 text-right">Answers</th></tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($byProduct as $id => $row)
                                <tr>
                                    <td class="py-2 font-semibold">{{ $productNames[$id] ?? '—' }}</td>
                                    <td class="py-2">{{ $labels[$row['top']->category] ?? 'Other' }} ({{ round($row['top']->n / max(1, $row['total']) * 100) }}%)</td>
                                    <td class="py-2 text-right tabular-nums">{{ $row['total'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </div>

        <section aria-labelledby="latest-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
            <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line bg-canvas/50 px-4 py-3">
                <h2 id="latest-title" class="text-sm font-semibold">Latest answers</h2>
                <span class="text-xs text-muted">The AI follows up again in 7 days (or on their date), up to 3 follow-ups</span>
            </header>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[52rem] text-sm">
                    <thead class="text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr><th scope="col" class="px-4 py-2">When</th><th scope="col" class="px-4 py-2">Customer</th><th scope="col" class="px-4 py-2">Product</th><th scope="col" class="px-4 py-2">Reason</th><th scope="col" class="px-4 py-2">Their words</th><th scope="col" class="px-4 py-2">CRA</th><th scope="col" class="px-4 py-2">Next follow-up</th></tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @forelse ($latest as $reason)
                            <tr>
                                <td class="px-4 py-2.5 whitespace-nowrap">{{ $reason->created_at->timezone($tz)->format('M j, g:i A') }}</td>
                                <td class="px-4 py-2.5"><a class="font-semibold hover:underline" href="{{ route('sms-reminders.conversations.index', ['phone' => $reason->phone_key, 'show' => 'all']) }}">{{ $names[$reason->phone_key] ?? $reason->phone_key }}</a></td>
                                <td class="px-4 py-2.5">{{ $reason->product?->name ?? '—' }}</td>
                                <td class="px-4 py-2.5"><span class="rounded-full border border-line px-2 py-0.5 text-xs font-semibold">{{ $reason->label() }}</span></td>
                                <td class="px-4 py-2.5">"{{ \Illuminate\Support\Str::limit((string) $reason->reason, 120) }}"</td>
                                <td class="px-4 py-2.5">{{ $reason->cra?->displayName() ?? '—' }}</td>
                                <td class="px-4 py-2.5 whitespace-nowrap">{{ in_array($reason->category, ['opted_out', 'wrong_number'], true) ? 'Never' : ($reason->reply?->follow_up_on?->format('M j') ?? '—') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-sm text-muted">No answers this month.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($latest->hasPages())
                <div class="border-t border-line px-4 py-2 text-xs">{{ $latest->links() }}</div>
            @endif
        </section>
    </div>
</x-layouts.app>
