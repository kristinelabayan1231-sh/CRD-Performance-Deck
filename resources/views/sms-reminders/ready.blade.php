{{-- Exclusive Lead Tracker → Ready to order: customers who replied YES and haven't ordered since; their chat, and a customer panel like Pancake's (Information: notes, orders and waybills; Create order). --}}
@php
    $control = 'h-9 w-full rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $field = 'h-10 w-full rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $tz = config('segmentation.timezone');
    $query = fn (array $extra) => array_filter([...request()->only(['cra', 'q']), ...$extra], fn ($value) => $value !== null && $value !== '');
    $exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null;
    $peso = fn (int|float $amount) => '₱'.number_format($amount);
@endphp

<x-layouts.app title="Ready to order">
    <div class="rect-buttons space-y-4">
        @if ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'ready', 'sub' => null, 'counts' => $counts])
        @else
            <header>
                <h1 class="text-xl font-semibold">Ready to order</h1>
            </header>
        @endif

        @include('sms-reminders._waiting', ['clocks' => $clocks])

        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div class="grid rounded-2xl border border-line bg-white shadow-sm lg:grid-cols-[18.75rem_minmax(0,1fr)] xl:grid-cols-[18.75rem_minmax(0,1fr)_25rem]">
            {{-- Customers ready to order --}}
            <section aria-label="Customers ready to order" class="min-w-0 border-b border-line lg:border-r lg:border-b-0">
                <form method="GET" action="{{ route('sms-reminders.ready.index') }}" class="grid gap-2 border-b border-line p-3">
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or number" aria-label="Search name or number" class="{{ $control }}">
                    @if (request('cra'))<input type="hidden" name="cra" value="{{ request('cra') }}">@endif
                    <p class="text-xs text-muted">Replied YES or reserved, and haven't ordered since. Reserved customers sit under their day; on that day they move to the top. Newest first. The clock counts minutes of your shift: gold after {{ \App\Services\HandOverClock::ringAgainMinutes() }} min, red (overdue, your supervisor sees it) after {{ \App\Services\HandOverClock::teamMinutes() }}.</p>
                </form>
                @if ($threads->isEmpty())
                    <p class="px-4 py-10 text-center text-sm text-muted">Nobody is waiting for their order.</p>
                @else
                    @php($stageOf = fn ($row) => ($aiFlows[$row['phone_key']] ?? null)?->stage)
                    {{-- Reserved customers: at the top on and after their day, at the bottom before it --}}
                    @php($todayOn = now($tz)->toDateString())
                    @php($reservedOf = fn ($row) => $reserved[$row['phone_key']] ?? null)
                    @php($notReserved = $threads->reject(fn ($row) => $reservedOf($row)))
                    @php($groups = [
                        'Process today · reserved' => $threads->filter(fn ($row) => $reservedOf($row)?->process_on->toDateString() <= $todayOn && $reservedOf($row))->sortBy(fn ($row) => $reservedOf($row)->process_on->toDateString()),
                        'Confirmed by customer' => $notReserved->filter(fn ($row) => $stageOf($row) === \App\Models\SmsAiFlow::CONFIRMED),
                        'Needs you · from the AI' => $notReserved->filter(fn ($row) => $stageOf($row) === \App\Models\SmsAiFlow::HANDED_OVER),
                        'Replied YES' => $notReserved->filter(fn ($row) => ! in_array($stageOf($row), [\App\Models\SmsAiFlow::CONFIRMED, \App\Models\SmsAiFlow::HANDED_OVER], true)),
                        'Reserved · upcoming' => $threads->filter(fn ($row) => $reservedOf($row) && $reservedOf($row)->process_on->toDateString() > $todayOn)->sortBy(fn ($row) => $reservedOf($row)->process_on->toDateString()),
                    ])
                    @php($groupBadges = [
                        'Process today · reserved' => 'bg-brand-500 text-ink',
                        'Confirmed by customer' => 'bg-brand-500 text-ink',
                        'Needs you · from the AI' => 'bg-[#fff1e6] text-[#9a3d06]',
                    ])
                    <div class="max-h-[40rem] overflow-y-auto">
                        @foreach ($groups as $groupLabel => $groupRows)
                            @continue($groupRows->isEmpty())
                            <h3 class="flex items-center justify-between border-b border-line bg-canvas/50 px-3.5 py-2 text-[0.6875rem] font-bold tracking-wide uppercase">
                                {{ $groupLabel }}
                                <span class="rounded-md px-1.5 py-px {{ $groupBadges[$groupLabel] ?? 'bg-canvas text-muted' }}">{{ $groupRows->count() }}</span>
                            </h3>
                            <ul class="divide-y divide-line border-b border-line">
                                @foreach ($groupRows as $row)
                            <li @class(['flex items-center', 'bg-[#fffbea]' => $row['phone_key'] === $phone])>
                                <a href="{{ route('sms-reminders.ready.index', $query(['phone' => $row['phone_key'], 'page' => $threads->currentPage() > 1 ? $threads->currentPage() : null])) }}"
                                   @if ($row['phone_key'] === $phone) aria-current="true" @endif
                                   class="flex min-w-0 flex-1 gap-2.5 px-3.5 py-3 hover:bg-brand-50/60">
                                    <span class="grid size-8.5 shrink-0 place-items-center rounded-full border border-brand-500 bg-white text-[0.6875rem] font-bold">{{ \Illuminate\Support\Str::of($row['name'] ?: '?')->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->join('') }}</span>
                                    <span class="grid min-w-0 flex-1 gap-0.5">
                                        {{-- How long the YES has waited in minutes of her shift (HandOverClock): gold, then red when overdue --}}
                                        @php($rowReserved = $reservedOf($row))
                                        @php($rowClock = $rowReserved ? null : ($clocks[$row['phone_key']] ?? null))
                                        <span class="flex justify-between gap-2"><strong class="truncate text-sm">{{ $row['name'] ?: $row['number'] }}</strong>
                                            @if ($rowReserved)
                                                {{-- Reserved: their day, Today, or how many days late --}}
                                                @php($daysLate = $rowReserved->daysLate($todayOn))
                                                @if ($daysLate > 0)
                                                    <span class="shrink-0 rounded-md bg-[#fde0e0] px-1.5 py-px text-[0.6875rem] font-bold text-[#a3271f]">{{ $daysLate }} {{ \Illuminate\Support\Str::plural('day', $daysLate) }} late</span>
                                                @elseif ($daysLate === 0)
                                                    <span class="shrink-0 rounded-md bg-[#ffe5a0] px-1.5 py-px text-[0.6875rem] font-bold text-[#473821]">Today</span>
                                                @else
                                                    <span class="shrink-0 rounded-md bg-[#ffe5a0] px-1.5 py-px text-[0.6875rem] font-semibold text-[#473821]">{{ $rowReserved->process_on->format('M j') }}</span>
                                                @endif
                                            @else
                                            @if ($rowClock)
                                                @include('sms-reminders._clock', ['minutes' => $rowClock['minutes']])
                                            @else
                                                <span class="shrink-0 text-[0.6875rem] text-muted">{{ $row['last_at']->timezone($tz)->isToday() ? $row['last_at']->timezone($tz)->format('g:i A') : ($row['last_at']->timezone($tz)->isYesterday() ? 'Yesterday' : $row['last_at']->timezone($tz)->format('M j')) }}</span>
                                            @endif
                                            @endif</span>
                                        <span class="truncate text-[0.8125rem] text-[#44443f]">“{{ $row['last_text'] }}”</span>
                                        @if ($rowReserved?->note)
                                            <span class="truncate text-[0.75rem]"><b>Note:</b> {{ $rowReserved->note }}</span>
                                        @endif
                                        @php($rowFlow = $aiFlows[$row['phone_key']] ?? null)
                                        @if ($rowFlow?->stage === \App\Models\SmsAiFlow::CONFIRMED)
                                            <span class="truncate text-[0.75rem]">{{ str_replace("\n", ' · ', \App\Services\SmsAiOrderFlow::itemLines($rowFlow->items ?? [])) }}</span>
                                            <span class="flex flex-wrap gap-1"><span class="rounded-md bg-brand-500 px-1.5 py-px text-[0.6875rem] font-semibold text-ink">AI-assisted</span>@if ($rowFlow->form['address_changed'] ?? false)<span class="rounded-md bg-[#fff1e6] px-1.5 py-px text-[0.6875rem] font-semibold text-[#9a3d06]">New address · check it</span>@endif</span>
                                        @elseif ($rowFlow?->stage === \App\Models\SmsAiFlow::HANDED_OVER)
                                            <span class="truncate text-[0.75rem] text-[#9a3d06]">{{ $rowFlow->note }}</span>
                                        @endif
                                        <span class="text-[0.6875rem] text-muted">{{ $row['products'] }}@if (isset($drafts[$row['phone_key']])) · <strong class="text-brand-700">order draft saved</strong>@endif</span>
                                    </span>
                                </a>
                                {{-- Call: their number goes to the CRA's phone, which dials it --}}
                                @if ($canDial)
                                    @include('sms-reminders._call-button', ['callUrl' => route('sms-reminders.conversations.call', $row['phone_key']), 'customer' => $row['name'], 'class' => 'mr-3 shrink-0'])
                                @endif
                            </li>
                                @endforeach
                            </ul>
                        @endforeach
                    </div>
                    @if ($threads->hasPages())
                        <div class="border-t border-line px-3 py-2 text-xs">{{ $threads->links() }}</div>
                    @endif
                @endif
            </section>

            {{-- Their chat, with Call and Mark reordered --}}
            <div class="min-w-0 border-b border-line xl:border-r xl:border-b-0">
                @include('sms-reminders._chat', ['earlierUrl' => $phone ? request()->fullUrlWithQuery(['phone' => $phone, 'all' => 1]) : null])
            </div>

            {{-- Customer panel, like Pancake's: Information (notes, orders and waybills) and Create order --}}
            @if ($thread)
                @php($latest = $thread['latest'])
                <aside aria-label="Customer panel" class="min-w-0 lg:col-span-2 xl:col-span-1">
                    @php($panelFlow = $aiFlows[$phone] ?? null)
                    {{-- Reserved: the day and note, Change day and Cancel reservation --}}
                    @if ($panelReserved = $reserved[$phone] ?? null)
                        @php($panelLate = $panelReserved->daysLate())
                        <div @class(['m-3 mb-0 rounded-xl px-3.5 py-3 text-ink', 'bg-brand-500' => $panelLate >= 0, 'border border-line bg-white' => $panelLate < 0])>
                            <p class="text-[0.6875rem] font-bold tracking-wide uppercase">
                                @if ($panelLate > 0)
                                    Reserved for {{ $panelReserved->process_on->format('D, M j') }} · {{ $panelLate }} {{ \Illuminate\Support\Str::plural('day', $panelLate) }} late
                                @elseif ($panelLate === 0)
                                    Reserved for today · {{ $panelReserved->process_on->format('D, M j') }}
                                @else
                                    Reserved for {{ $panelReserved->process_on->format('D, M j') }}
                                @endif
                            </p>
                            @if ($panelReserved->note)
                                <p class="text-sm font-bold">{{ $panelReserved->note }}</p>
                            @endif
                            <p class="text-xs">Set by {{ $panelReserved->reserver?->displayName() ?? 'their CRA' }} on {{ $panelReserved->created_at->timezone($tz)->format('M j') }}. {{ $panelLate >= 0 ? 'Call to confirm, then Create order.' : 'The reserve text goes out that morning, and you get a reminder.' }}</p>
                            <div class="mt-2.5 flex gap-1.5">
                                @include('sms-reminders._reserve', ['latest' => $latest, 'reservation' => $panelReserved, 'variant' => 'card', 'idSuffix' => 'card'])
                                <form method="POST" action="{{ route('sms-reminders.reservations.destroy', $panelReserved) }}">
                                    @csrf @method('DELETE')
                                    <input type="hidden" name="cra" value="{{ request('cra') }}">
                                    <button type="submit" class="h-8 rounded-lg border border-ink/15 bg-white/60 px-3 text-xs font-semibold hover:bg-white">Cancel reservation</button>
                                </form>
                            </div>
                        </div>
                    @endif
                    @if ($panelFlow?->stage === \App\Models\SmsAiFlow::CONFIRMED)
                        <div class="m-3 mb-0 rounded-xl bg-brand-500 px-3.5 py-3 text-ink">
                            <p class="text-[0.6875rem] font-bold tracking-wide uppercase">Confirmed by text · {{ $panelFlow->updated_at->timezone($tz)->format('M j, g:i A') }}</p>
                            <p class="text-sm font-bold">{{ str_replace("\n", ' · ', \App\Services\SmsAiOrderFlow::itemLines($panelFlow->items ?? [])) }} + shipping</p>
                            <p class="text-xs">Filled in by the AI, free shipping. Call to confirm the order and payment, offer a TSD add-on, then Create order.</p>
                        </div>
                    @elseif ($panelFlow?->stage === \App\Models\SmsAiFlow::HANDED_OVER)
                        <div class="m-3 mb-0 rounded-xl border border-[#f97316] bg-[#fff1e6] px-3.5 py-3 text-ink">
                            <p class="text-[0.6875rem] font-bold tracking-wide uppercase">Handed over by the AI</p>
                            <p class="text-sm">{{ $panelFlow->note }}</p>
                        </div>
                    @endif
                    {{-- Said yes, but not interested on the call: the reason, and off this list --}}
                    @php($notInterestedOpen = $errors->has('reason') || $errors->has('note') || $errors->has('follow_up_on'))
                    <div class="flex justify-end px-3 pt-3">
                        <button type="button" data-open-dialog="not-interested-dialog" class="h-9 rounded-lg border border-ink bg-ink px-3.5 text-xs font-semibold text-white hover:bg-[#2a2a2a]">Not interested</button>
                    </div>
                    <dialog id="not-interested-dialog" @if ($notInterestedOpen) data-open-now @endif aria-labelledby="not-interested-title" class="m-auto w-[min(28rem,calc(100vw-2rem))] rounded-2xl border border-line p-0 shadow-xl backdrop:bg-ink/45">
                        <form method="POST" action="{{ route('sms-reminders.ready.not-interested', array_filter(['phoneKey' => $phone, 'cra' => request('cra')])) }}">
                            @csrf
                            <header class="flex items-start gap-3 border-b border-line px-5 py-4">
                                <div class="flex-1">
                                    <h2 id="not-interested-title" class="text-base font-semibold">{{ $latest->firstName() ?: 'They' }} said yes, but not interested on the call</h2>
                                    <p class="text-sm text-muted">Why? The reason goes to Reasons and AI Performance.</p>
                                </div>
                                <button type="button" data-close-dialog aria-label="Close" class="text-xl leading-none text-muted hover:text-ink">×</button>
                            </header>
                            <fieldset class="grid gap-2 px-5 py-4">
                                <legend class="mb-2 text-xs font-semibold text-muted">Reason</legend>
                                @foreach (\App\Http\Controllers\ReadyToOrderController::NOT_INTERESTED_REASONS as $reasonKey => $reasonLabel)
                                    <label class="flex items-center gap-2.5 rounded-lg border border-line px-3 py-2.5 text-sm has-checked:border-brand-500 has-checked:bg-brand-50">
                                        <input type="radio" name="reason" value="{{ $reasonKey }}" required @checked(old('reason', 'has_stock') === $reasonKey) class="size-4 accent-brand-600">
                                        <span class="font-semibold">{{ $reasonLabel }}</span>
                                    </label>
                                    @if ($reasonKey === 'has_stock')
                                        <label class="flex items-center gap-2 pl-9 text-sm">Follow up on
                                            <input type="date" name="follow_up_on" value="{{ old('follow_up_on', now($tz)->addWeeks(3)->toDateString()) }}" min="{{ now($tz)->addDay()->toDateString() }}" class="h-9 rounded-lg border border-line px-2 text-sm">
                                        </label>
                                    @endif
                                @endforeach
                                <label class="grid gap-1 text-sm">Note <span class="text-xs text-muted">(needed for Other)</span>
                                    <input type="text" name="note" maxlength="500" value="{{ old('note') }}" class="h-9 rounded-lg border border-line px-2.5 text-sm">
                                </label>
                                @if ($notInterestedOpen)
                                    <p role="alert" class="text-sm text-coral-700">{{ $errors->first('reason') ?: $errors->first('note') ?: $errors->first('follow_up_on') }}</p>
                                @endif
                            </fieldset>
                            <p class="px-5 pb-3 text-xs leading-relaxed text-muted">They leave Ready to order and show as Not interested in Conversations. Automatic follow-ups stop, except "May stock pa", which gets one follow-up on the day above. No text is sent.</p>
                            <footer class="flex justify-end gap-2 border-t border-line bg-canvas/50 px-5 py-3">
                                <button type="button" data-close-dialog class="h-9 rounded-lg border border-line bg-white px-4 text-sm font-semibold">Cancel</button>
                                <button type="submit" class="h-9 rounded-lg bg-ink px-4 text-sm font-semibold text-white">Save</button>
                            </footer>
                        </form>
                    </dialog>
                    <script>
                        (() => {
                            const dialog = document.getElementById('not-interested-dialog');
                            document.querySelectorAll('[data-open-dialog="not-interested-dialog"]').forEach((button) => button.addEventListener('click', () => dialog.showModal()));
                            dialog.querySelectorAll('[data-close-dialog]').forEach((button) => button.addEventListener('click', () => dialog.close()));
                            if (dialog.hasAttribute('data-open-now')) {
                                dialog.showModal();
                            }
                        })();
                    </script>
                    <nav aria-label="Customer panel tabs" class="grid grid-cols-2 border-b border-line">
                        @foreach (['info' => ['Information', route('sms-reminders.ready.index', $query(['phone' => $phone]))], 'order' => ['Create order', route('sms-reminders.ready.index', $query(['phone' => $phone, 'order' => 1]))]] as $key => [$label, $url])
                            <a href="{{ $url }}" @if ($tab === $key) aria-current="page" @endif
                               @class(['grid h-11 place-items-center border-b-2 text-[0.8125rem] font-semibold', 'border-ink text-ink' => $tab === $key, 'border-transparent text-muted hover:text-ink' => $tab !== $key])>{{ $label }}</a>
                        @endforeach
                    </nav>

                    @if ($tab === 'info')
                        {{-- Notes: saved on the customer in Pancake --}}
                        <section aria-label="Notes" class="grid gap-2.5 border-b border-line px-4 py-3.5">
                            <div class="flex items-center justify-between">
                                <h2 class="text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Notes · saved to Pancake</h2>
                                @if ($info)<span class="text-[0.6875rem] text-muted">{{ count($info['notes']) }} {{ \Illuminate\Support\Str::plural('note', count($info['notes'])) }}</span>@endif
                            </div>
                            @foreach ($info['notes'] ?? [] as $note)
                                <div @class(['rounded-[0.625rem] px-3 py-2.5 text-[0.8125rem] leading-snug', 'bg-[#fffbea]' => $loop->first, 'bg-[#f6f6f5]' => ! $loop->first])>
                                    <p class="break-words whitespace-pre-line">{{ $note['message'] }}</p>
                                    <p class="mt-1 text-[0.6875rem] text-muted">{{ $note['by'] }}@if ($note['at']) · {{ $note['at']->timezone($tz)->format('M j, g:i A') }}@endif</p>
                                </div>
                            @endforeach
                            @if ($info && $info['notes'] === [])
                                <p class="text-xs text-muted">No notes for this customer yet.</p>
                            @endif
                            <form method="POST" action="{{ route('sms-reminders.ready.note', $phone) }}" class="flex gap-1.5">
                                @csrf
                                @if (request('cra'))<input type="hidden" name="cra" value="{{ request('cra') }}">@endif
                                <label class="sr-only" for="ready-note">Add a note</label>
                                <input id="ready-note" name="message" required maxlength="500" value="{{ old('message') }}" placeholder="Add a note (Enter to save)" class="{{ $control }} bg-[#f6f6f5]">
                                <button type="submit" class="h-9 shrink-0 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">Save</button>
                            </form>
                        </section>

                        {{-- Recent orders, with their waybills --}}
                        <section aria-label="Recent orders" class="pb-3">
                            <div class="flex items-center gap-2.5 px-4 pt-3 pb-2">
                                <h2 class="text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Recent orders ({{ count($info['orders'] ?? []) }})</h2>
                                <span class="h-px flex-1 bg-line"></span>
                                <span class="text-[0.6875rem] text-muted">from Pancake</span>
                            </div>
                            @if ($infoError)
                                <p class="mx-3 rounded-lg bg-coral-50 p-3 text-sm text-coral-700">{{ $infoError }}</p>
                            @elseif (($info['orders'] ?? []) === [])
                                <p class="px-4 py-6 text-center text-sm text-muted">No orders in Pancake for this number.</p>
                            @endif
                            @foreach ($info['orders'] ?? [] as $order)
                                @php($tone = ['good' => 'bg-[#d4edbc] text-[#11734b]', 'bad' => 'bg-[#fde0e0] text-[#a3271f]', 'neutral' => 'bg-[#fff4cc] text-[#5c4100]'][$order['tone']])
                                <details @if ($loop->first) open @endif class="group mx-3 mb-3 overflow-hidden rounded-[0.875rem] border border-line">
                                    <summary class="flex cursor-pointer list-none items-center gap-2 bg-[#f6f6f5] px-3 py-2.5">
                                        <strong class="text-sm tabular-nums">#{{ $order['number'] }}</strong>
                                        <span class="truncate text-[0.71875rem] text-[#5c5c57]">{{ $loop->first ? $order['page'] : $order['created_at']?->timezone($tz)->format('M j').' · '.collect($order['items'])->pluck('name')->join(', ').' · '.$peso($order['total']) }}</span>
                                        <span class="flex-1"></span>
                                        <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[0.6875rem] font-bold {{ $tone }}">{{ $order['status'] }}</span>
                                        <svg class="size-3.5 shrink-0 text-muted transition group-open:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                                    </summary>
                                    @if ($order['tone'] !== 'bad')
                                        <p class="flex flex-wrap items-center gap-1 border-b border-[#eeeeec] px-3 py-2 text-[0.6875rem] text-[#5c5c57]">
                                            @foreach ($order['steps'] as $step)
                                                @if (! $loop->first)<span aria-hidden="true">›</span>@endif
                                                <span @class(['font-bold text-[#11734b]' => $step['done'] && $loop->last, 'font-semibold text-ink' => $step['done'] && ! $loop->last])>{{ $step['label'] }}@if ($step['done'] && $loop->last && $step['at']) {{ $step['at']->timezone($tz)->format('M j') }}@endif</span>
                                            @endforeach
                                        </p>
                                    @endif
                                    <div class="grid gap-2 p-3 text-[0.8125rem] leading-snug">
                                        <p class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg><span>{{ $order['name'] }} · <span class="tabular-nums">{{ $order['phone'] }}</span></span></p>
                                        <p class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s7-6 7-11a7 7 0 0 0-14 0c0 5 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/></svg><span>{{ $order['address'] ?: 'No address' }}</span></p>
                                        <p class="flex justify-between gap-2.5"><span class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4h2l2 11h12l2-8H6"/><circle cx="9" cy="19" r="1.5"/><circle cx="18" cy="19" r="1.5"/></svg><span>@foreach ($order['items'] as $item)<strong>{{ $item['name'] }}</strong> × {{ $item['quantity'] }}@if (! $loop->last), @endif @endforeach</span></span><strong class="shrink-0 tabular-nums">{{ $peso($order['cod'] ?: $order['total']) }}{{ $order['cod'] ? ' COD' : '' }}</strong></p>
                                    </div>

                                    @if ($waybill = $order['waybill'])
                                        <div class="mx-3 mb-3 grid gap-1.5 rounded-xl bg-[#fff8e1] px-3 py-2.5 text-[0.78125rem]">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="rounded-full bg-[#d9261c] px-2.5 py-0.5 text-[0.6875rem] font-bold text-white">{{ $waybill['courier'] }}</span>
                                                <strong class="text-[0.84375rem] tracking-wide tabular-nums" data-tracking>{{ $waybill['tracking'] }}</strong>
                                                <button type="button" aria-label="Copy tracking number" title="Copy" class="rounded p-0.5 text-[#6b6b66] hover:text-ink"
                                                        onclick="navigator.clipboard.writeText(this.previousElementSibling.textContent.trim()); this.title = 'Copied'">
                                                    <svg class="size-[0.9375rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/></svg>
                                                </button>
                                                <span class="flex-1"></span>
                                                @if ($waybill['url'])
                                                    <a href="{{ $waybill['url'] }}" target="_blank" rel="noopener noreferrer" class="flex h-8 items-center gap-1.5 rounded-lg border border-[#d9d9d6] bg-white px-2.5 text-xs font-semibold hover:border-ink">
                                                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/></svg>View waybill
                                                    </a>
                                                @endif
                                            </div>
                                            <dl class="grid gap-0.5">
                                                @foreach (array_filter([
                                                    'Courier status' => $waybill['status'] ? $waybill['status'].($waybill['attempts'] ? ' · '.$waybill['attempts'].' '.\Illuminate\Support\Str::plural('attempt', $waybill['attempts']) : '') : null,
                                                    'Picked up' => $waybill['picked_up_at']?->timezone($tz)->format('M j, g:i A'),
                                                    'Delivered' => $waybill['delivered_at']?->timezone($tz)->format('M j, g:i A'),
                                                    'Rider · sort code' => collect([$waybill['rider'], $waybill['sort_code']])->filter()->join(' · ') ?: null,
                                                ]) as $label => $value)
                                                    <div class="flex justify-between gap-3"><dt class="text-[#5c5c57]">{{ $label }}</dt><dd class="text-right font-medium">{{ $value }}</dd></div>
                                                @endforeach
                                            </dl>
                                        </div>
                                    @endif

                                    <dl class="grid gap-0.5 px-3 pb-3 text-[0.78125rem]">
                                        @foreach (array_filter([
                                            'Created' => $order['created_at']?->timezone($tz)->format('M j, g:i A'),
                                            'Status updated' => $order['updated_at']?->timezone($tz)->format('M j, g:i A'),
                                            'Seller' => $order['seller'],
                                            'Order note' => $order['note'],
                                            'Print note' => $order['note_print'],
                                        ]) as $label => $value)
                                            <div class="flex justify-between gap-3"><dt class="text-[#5c5c57]">{{ $label }}</dt><dd class="text-right">{{ $value }}</dd></div>
                                        @endforeach
                                        @if ($order['tags'])
                                            <dd class="mt-1.5 flex flex-wrap gap-1">
                                                @foreach ($order['tags'] as $tag)
                                                    <span class="rounded-full border border-[#d9d9d6] bg-white px-2 py-0.5 text-[0.6875rem] font-semibold">{{ $tag }}</span>
                                                @endforeach
                                            </dd>
                                        @endif
                                    </dl>
                                </details>
                            @endforeach
                        </section>
                    @elseif ($formError)
                        <p class="m-4 rounded-lg bg-coral-50 p-4 text-sm text-coral-700">{{ $formError }}</p>
                    @else
                        {{-- Create order: filled in first; nothing goes to Pancake until Create --}}
                        <form method="POST" action="{{ route('sms-reminders.ready.create', $phone) }}" class="flex flex-col"
                              onsubmit="if (event.submitter && event.submitter.value === 'create') return confirm('Create this order in Pancake POS now? It goes in as a New order under {{ $latest->cra?->pancake_name }}.');">
                            @csrf
                            @if (request('cra'))<input type="hidden" name="cra" value="{{ request('cra') }}">@endif
                            @foreach (['original_address' => $form['address'] ?? '', 'province_id' => $form['province_id'] ?? '', 'district_id' => $form['district_id'] ?? '', 'commune_id' => $form['commune_id'] ?? '', 'location' => $form['location'] ?? '', 'page_id' => $form['page_id'] ?? '', 'warehouse_id' => $form['warehouse_id'] ?? '', 'last_order' => $form['last_order'] ?? ''] as $name => $value)
                                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                            @endforeach

                            @php($section = 'flex items-center gap-2 border-b border-[#eeeeec] px-4 py-3 text-[0.84375rem] font-bold')
                            @php($amountField = str_replace(['w-full', 'h-10'], ['w-24', 'h-8'], $field))
                            @php($noteField = str_replace(['w-full', 'h-10'], ['w-56', 'h-8'], $field))
                            <h2 class="{{ $section }}">
                                <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M3 20c0-3.5 3-5.5 6-5.5s6 2 6 5.5M16 8h5M16 12h5M18 16h3"/></svg>Customer
                                <span class="flex-1"></span><span class="text-[0.6875rem] font-medium text-muted">{{ $form['last_order'] ? 'from their order of '.$form['last_order'] : 'no earlier order in Pancake' }}</span>
                            </h2>
                            <div class="grid gap-2 border-b-[6px] border-canvas px-4 py-3">
                                <div class="grid grid-cols-2 gap-2">
                                    <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Customer name<input name="bill_full_name" required maxlength="120" value="{{ old('bill_full_name', $form['bill_full_name']) }}" class="{{ $field }} font-medium text-ink"></label>
                                    <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Contact #<input name="bill_phone_number" required maxlength="20" value="{{ old('bill_phone_number', $form['bill_phone_number']) }}" class="{{ $field }} font-medium text-ink tabular-nums"></label>
                                </div>
                                <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Address
                                    <input name="address" required maxlength="300" value="{{ old('address', $form['address']) }}" class="{{ $field }} font-medium text-ink">
                                    <span class="font-normal text-muted">{{ $form['location'] ? $form['location'].' · from their last order. Change the address and Pancake reads the new one.' : 'Type the full address with barangay, city and province: Pancake reads it.' }}</span>
                                </label>
                            </div>

                            <h2 class="{{ $section }}">
                                <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4h2l2 11h12l2-8H6"/><circle cx="9" cy="19" r="1.5"/><circle cx="18" cy="19" r="1.5"/></svg>Product
                            </h2>
                            <div class="grid gap-1.5 border-b-[6px] border-canvas px-4 py-3">
                                <div class="overflow-hidden rounded-[0.625rem] border border-line">
                                    <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem_4.25rem] gap-1.5 bg-[#f6f6f5] px-2.5 py-2 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">
                                        <span>Product</span><span>Qty</span><span>Price</span><span class="text-right">Total</span>
                                    </div>
                                    @foreach ($form['items'] as $index => $item)
                                        <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem_4.25rem] items-center gap-1.5 px-2.5 py-2">
                                            <span class="truncate text-[0.8125rem] font-semibold">{{ $item['name'] }}</span>
                                            @foreach (['variation_id', 'product_id', 'name'] as $key)<input type="hidden" name="items[{{ $index }}][{{ $key }}]" value="{{ $item[$key] }}">@endforeach
                                            <input type="number" name="items[{{ $index }}][quantity]" min="0" max="999" value="{{ $item['quantity'] }}" aria-label="Quantity of {{ $item['name'] }}" title="0 takes it off" class="{{ $field }} px-2 tabular-nums">
                                            <input type="number" name="items[{{ $index }}][price]" min="0" value="{{ $item['price'] }}" aria-label="Price each of {{ $item['name'] }}" class="{{ $field }} px-2 tabular-nums">
                                            <span class="text-right text-[0.8125rem] font-semibold tabular-nums">{{ $peso($item['quantity'] * $item['price']) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                                @php($newIndex = count($form['items']))
                                <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem] gap-1.5">
                                    <select name="items[{{ $newIndex }}][variation_id]" aria-label="Add a product" class="{{ $field }}">
                                        <option value="">+ Add a product</option>
                                        @foreach (collect($products)->groupBy('name') as $productName => $variations)
                                            <optgroup label="{{ $productName }}">
                                                @foreach ($variations as $product)
                                                    <option value="{{ $product['variation_id'] }}">{{ $product['label'] ?? $product['name'] }} · {{ $peso($product['price']) }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                    <input type="number" name="items[{{ $newIndex }}][quantity]" min="0" max="999" value="1" aria-label="Quantity of the added product" class="{{ $field }} px-2 tabular-nums">
                                    <input type="number" name="items[{{ $newIndex }}][price]" min="0" placeholder="List" aria-label="Price each of the added product" class="{{ $field }} px-2 tabular-nums">
                                </div>
                                <span class="text-[0.6875rem] text-muted">Each product is a bundle from Pancake ("2 AudiCure" = 2 bottles): Qty is how many of that bundle. Quantity 0 takes an item off. An added product shows after Save draft.</span>
                            </div>

                            @php($itemsTotal = collect($form['items'])->sum(fn ($item) => $item['quantity'] * $item['price']))
                            <h2 class="{{ $section }}">
                                <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M16 15h2"/></svg>Payment
                                <span class="flex-1"></span><span class="text-[0.6875rem] font-medium text-muted">Cash on delivery</span>
                            </h2>
                            <div class="grid gap-1.5 border-b-[6px] border-canvas px-4 py-3 text-[0.8125rem]">
                                <label class="flex items-center gap-2"><input type="checkbox" name="free_shipping" value="1" @checked(old('free_shipping', $form['free_shipping'] ?? false)) class="rounded border-[#d9d9d6]">Free shipping</label>
                                <div class="flex justify-between"><span class="text-[#5c5c57]">Subtotal</span><strong class="tabular-nums">{{ $peso($itemsTotal) }}</strong></div>
                                <label class="flex items-center justify-between"><span class="whitespace-nowrap text-[#5c5c57]">Shipping fee (₱)</span><input type="number" name="shipping_fee" required min="0" value="{{ old('shipping_fee', $form['shipping_fee']) }}" class="{{ $amountField }} text-right tabular-nums"></label>
                                <label class="flex items-center justify-between"><span class="whitespace-nowrap text-[#5c5c57]">Discount (₱)</span><input type="number" name="discount" min="0" value="{{ old('discount', $form['discount'] ?? 0) }}" class="{{ $amountField }} text-right tabular-nums"></label>
                            </div>

                            <h2 class="{{ $section }}">
                                <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>Other information
                            </h2>
                            <div class="grid gap-1.5 px-4 py-3 text-[0.8125rem]">
                                <div class="flex justify-between gap-3"><span class="text-[#5c5c57]">Order source</span><span class="text-right">Their last order's page</span></div>
                                <div class="flex justify-between gap-3"><span class="text-[#5c5c57]">Seller · tag</span><span class="text-right">{{ $latest->cra?->pancake_name ?: 'the CRA' }} · {{ $latest->cra?->exclusive_tag_name ?: 'her POS tag' }}</span></div>
                                @php($crdTag = old('crd_tag', $form['crd_tag'] ?? null))
                                <fieldset class="flex items-center justify-between gap-3">
                                    <legend class="float-left text-[#5c5c57]">CRD tag</legend>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        @foreach (['segmentation' => 'Segmentation', 'broadcast' => 'Broadcast'] as $value => $label)
                                            <label class="cursor-pointer rounded-lg border border-[#d9d9d6] bg-white px-3 py-1.5 text-center text-xs font-semibold hover:border-ink has-[:checked]:border-ink has-[:checked]:bg-ink has-[:checked]:text-white has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-brand-400">
                                                <input type="radio" name="crd_tag" value="{{ $value }}" @checked($crdTag === $value) class="sr-only">{{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </fieldset>
                                @if (! $crdTag)
                                    <p class="text-right text-[0.6875rem] text-muted">Pick one before Create order</p>
                                @endif
                                <label class="flex items-center justify-between gap-3"><span class="shrink-0 text-[#5c5c57]">Note order</span><input name="note" maxlength="500" value="{{ old('note', $form['note'] ?? '') }}" placeholder="e.g. call before delivery" class="{{ $noteField }} min-w-0"></label>
                                <label class="flex items-center justify-between gap-3"><span class="shrink-0 text-[#5c5c57]">Note print order</span><input name="note_print" maxlength="300" value="{{ old('note_print', $form['note_print'] ?? '') }}" placeholder="Printed on the waybill" class="{{ $noteField }} min-w-0"></label>
                            </div>

                            @php($shipping = ($form['free_shipping'] ?? false) ? 0 : $form['shipping_fee'])
                            <div class="grid gap-2.5 border-t border-line px-4 py-3">
                                <div class="flex items-baseline justify-between"><span class="font-semibold">COD total</span><strong class="text-lg tabular-nums">{{ $peso(max(0, $itemsTotal + $shipping - ($form['discount'] ?? 0))) }}</strong></div>
                                <div class="grid grid-cols-[1fr_1fr_1.4fr] gap-2">
                                    <a href="{{ route('sms-reminders.ready.index', $query(['phone' => $phone])) }}" class="grid h-10 place-items-center rounded-lg border border-[#d9d9d6] bg-white text-xs font-semibold hover:border-ink">Clear</a>
                                    <button type="submit" formaction="{{ route('sms-reminders.ready.draft', $phone) }}" class="h-10 rounded-lg border border-[#d9d9d6] bg-white text-xs font-semibold hover:border-ink">Save draft</button>
                                    <button type="submit" name="action" value="create" class="h-10 rounded-lg bg-ink text-[0.8125rem] font-bold text-white hover:bg-black">Create order</button>
                                </div>
                                <p class="text-[0.6875rem] text-muted">Totals update after Save draft. Nothing is sent until Create: it goes to Pancake POS as New, under {{ $latest->cra?->pancake_name ?: 'the CRA' }} with {{ $latest->cra?->exclusive_tag_name ?: 'her POS tag' }} + {{ \App\Services\PancakeOrderCreator::CRD_TAGS[$crdTag] ?? 'the CRD tag you pick' }}.</p>
                            </div>
                        </form>
                    @endif
                </aside>
            @endif
        </div>
    </div>
</x-layouts.app>
