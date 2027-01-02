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

                        @include('pancake-inbox._orders')
                    @elseif ($formError)
                        <p class="m-4 rounded-lg bg-coral-50 p-4 text-sm text-coral-700">{{ $formError }}</p>
                    @else
                        {{-- Create order: filled in first; nothing goes to Pancake until Create --}}
                        @include('orders._create-form', [
                            'createUrl' => route('sms-reminders.ready.create', $phone),
                            'draftUrl' => route('sms-reminders.ready.draft', $phone),
                            'clearUrl' => route('sms-reminders.ready.index', $query(['phone' => $phone])),
                            'hidden' => array_filter(['cra' => request('cra')]),
                            'sourceLabel' => 'Their last order\'s page',
                            'sellerName' => $latest->cra?->pancake_name,
                            'sellerTag' => $latest->cra?->exclusive_tag_name ?: 'her POS tag',
                        ])
                    @endif
                </aside>
            @endif
        </div>
    </div>
</x-layouts.app>
