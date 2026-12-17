@php
    use App\Models\RestockReminder;

    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $submit = 'this.form.submit()';
    $tz = config('segmentation.timezone');
    $canViewAll = auth()->user()->can('sms_reminders.view_all');
    $status = $filters['status'] ?? null;
@endphp

<x-dynamic-component :component="request()->boolean('embed') ? 'layouts.bare' : 'layouts.app'" title="SMS Reminders">
    <div @class(['space-y-4', 'p-5' => request()->boolean('embed')])>
        {{-- The Exclusive Lead Tracker's own header for an exclusive CRA's texts; nothing inside its Settings (embed) --}}
        @php($exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null)
        @if (request()->boolean('embed'))
        @elseif ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'leads', 'sub' => 'texts'])
        @else
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Segmentation Tracker <span class="text-sm font-normal text-muted">· Today's texts</span></h1>
                <p class="text-sm text-muted">The customers on each CRA's tracker list for <span class="font-semibold text-ink">{{ $leadDay->format('D, M j') }}</span> (Segmentation and Exclusive Lead Tracker), one text each from their CRA's own phone, so fewer need a call. Each window sends half list texts, half follow-ups, today's before those carried over; list texts carried over more than {{ config('sms_reminders.carry_days') }} days wait for the CRA to send by hand; late follow-ups still go, likely to reorder first.</p>
            </div>
        </header>
        @include('segmentation._tabs', ['openReplies' => $replies])
        @endif

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif
        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @unless ($enabled)
            <div role="status" class="rounded-lg border border-line bg-white px-4 py-3 text-sm">
                SMS Reminders is <span class="font-semibold">off</span>: the list is built every morning, but no texts go out.
                @can('sms_reminders.manage') <a href="{{ route('settings.sms-reminders.index') }}" class="font-semibold text-brand-600 hover:underline">Turn it on in Settings → SMS Reminders</a>. @endcan
            </div>
        @endunless

        @if ($onExclusiveTracker && ! request()->boolean('embed'))
            {{-- The Exclusive Lead Tracker's Texts: its toolbar and texts strip, then the list's own filters --}}
            @include('exclusive-leads._toolbar', ['bar' => [
                'action' => route('sms-reminders.index'), 'dayParam' => 'date', 'day' => $day, 'today' => $today,
                'hidden' => ['cra' => request('cra'), 'status' => $status, 'kind' => $filters['kind'] ?? null, 'per_page' => request('per_page')],
            ]])
            @php($strip = $cra ? \App\Support\SmsTextsStrip::for(auth()->user(), $cra, $day) : null)
            @if ($strip)
                @include('exclusive-leads._texts-strip')
            @else
                {{-- All CRAs: the counts, and "pick a CRA" to send --}}
                @include('sms-reminders._sending')
            @endif
            @if ($isToday)
                @include('sms-reminders._who-first')
            @endif
            @php($pill = 'flex h-9 items-center gap-1.5 rounded-full border px-3.5 text-[0.8125rem] font-semibold whitespace-nowrap tabular-nums')
            @php($kind = $filters['kind'] ?? null)
            <div class="flex flex-wrap items-center gap-2" aria-label="Show">
                <nav class="flex flex-wrap gap-1" aria-label="Status">
                    @foreach (['' => ['All', $counts['all']], 'sent' => ['Sent', $counts['sent']], 'send' => ['In queue', $counts['toSend']], 'failed' => ['Failed', $counts['failed']], 'out' => ['Left out', $counts['excluded'] + $counts['skipped']]] as $value => [$name, $count])
                        <a href="{{ request()->fullUrlWithQuery(['status' => $value ?: null, 'page' => null]) }}" @if (($status ?? '') === $value) aria-current="page" @endif
                           @class([$pill, 'border-ink bg-ink text-white [&>b]:text-brand-500' => ($status ?? '') === $value, 'border-[#d9d9d6] bg-white text-ink hover:border-ink [&>b]:text-muted' => ($status ?? '') !== $value])>{{ $name }} <b>{{ number_format($count) }}</b></a>
                    @endforeach
                </nav>
                <span class="h-6 w-px bg-line" aria-hidden="true"></span>
                <nav class="flex flex-wrap gap-1" aria-label="Kind">
                    @foreach (['' => 'Both', RestockReminder::REMINDER => 'First texts', RestockReminder::FOLLOW_UP => 'Follow-ups'] as $value => $name)
                        <a href="{{ request()->fullUrlWithQuery(['kind' => $value ?: null, 'page' => null]) }}" @if (($kind ?? '') === $value) aria-current="page" @endif
                           @class([$pill, 'h-8 border-ink bg-ink text-white' => ($kind ?? '') === $value, 'h-8 border-[#d9d9d6] bg-white text-ink hover:border-ink' => ($kind ?? '') !== $value])>{{ $name }}</a>
                    @endforeach
                </nav>
                <span class="h-6 w-px bg-line" aria-hidden="true"></span>
                @php($highRts = ($filters['rts'] ?? null) === 'high')
                <a href="{{ request()->fullUrlWithQuery(['rts' => $highRts ? null : 'high', 'page' => null]) }}" @if ($highRts) aria-current="page" @endif
                   title="Customers with 3+ orders and half or more returned: texted last"
                   @class([$pill, 'h-8 border-ink bg-ink text-white [&>b]:text-brand-500' => $highRts, 'h-8 border-[#d9d9d6] bg-white text-ink hover:border-ink [&>b]:text-muted' => ! $highRts])>High RTS <b>{{ number_format($highRtsCount) }}</b></a>
                <div class="ml-auto flex items-center gap-2">
                    @if ($isToday && $failedIds)
                        <form method="POST" action="{{ route('sms-reminders.bulk') }}"
                              onsubmit="return confirm(@js('Send the '.count($failedIds).' failed texts again? Some may have gone out already: check the phone first.'))">
                            @csrf
                            @foreach ($failedIds as $id)
                                <input type="hidden" name="ids[]" value="{{ $id }}">
                            @endforeach
                            <input type="hidden" name="date" value="{{ $day->toDateString() }}">
                            <input type="hidden" name="cra" value="{{ $craId }}">
                            <input type="hidden" name="include" value="1">
                            <button type="submit" class="{{ $pill }} border-[#d9d9d6] bg-white text-ink hover:border-ink">Retry failed · {{ number_format(count($failedIds)) }}</button>
                        </form>
                    @endif
                    <form method="GET" action="{{ route('sms-reminders.index') }}">
                        @foreach (request()->except(['per_page', 'page']) as $name => $value)
                            @if (is_string($value))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                        @endforeach
                        <label class="flex items-center gap-2 text-xs font-semibold text-muted">Per page
                            <select name="per_page" onchange="{{ $submit }}" class="{{ $control }} text-ink">
                                @foreach ($perPageOptions as $option)
                                    <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                        </label>
                    </form>
                </div>
            </div>
        @else
        <form method="GET" action="{{ route('sms-reminders.index') }}" class="flex flex-wrap items-end gap-3 rounded-2xl border border-line bg-white p-4" aria-label="Day and CRA">
            <label class="flex flex-col gap-1.5 text-xs font-semibold tracking-wide text-muted uppercase">
                Reminder day
                <input type="date" name="date" value="{{ $day->toDateString() }}" onchange="{{ $submit }}" class="{{ $control }} text-ink normal-case">
            </label>
            @if ($onExclusiveTracker)
                {{-- The Exclusive Lead Tracker's header picks the CRA --}}
                <input type="hidden" name="cra" value="{{ $craId }}">
            @elseif ($canViewAll)
                <label class="flex flex-col gap-1.5 text-xs font-semibold tracking-wide text-muted uppercase">
                    CRA
                    <select name="cra" onchange="{{ $submit }}" class="{{ $control }} text-ink normal-case">
                        <option value="">All CRAs</option>
                        @foreach ($cras as $option)
                            <option value="{{ $option->id }}" @selected($craId === $option->id)>{{ $option->displayName() }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <div class="flex flex-col gap-1.5">
                <span class="text-xs font-semibold tracking-wide text-muted uppercase">Show</span>
                <div class="flex gap-1.5">
                    @foreach (['' => 'All · '.$counts['all'], 'send' => 'To send · '.$counts['toSend'], 'follow' => 'Follow-ups · '.$counts['followUps'], 'sent' => 'Sent · '.$counts['sent'], 'out' => 'Left out · '.($counts['excluded'] + $counts['skipped']), ...($counts['failed'] ? ['failed' => 'Failed · '.$counts['failed']] : [])] as $value => $name)
                        <a href="{{ request()->fullUrlWithQuery(['status' => $value ?: null, 'page' => null]) }}"
                           @class(['grid h-9 place-items-center rounded-lg border px-3 text-xs font-semibold tabular-nums', 'border-brand-500 bg-brand-50 text-brand-700' => ($status ?? '') === $value, 'border-line bg-white text-muted hover:border-brand-400 hover:text-brand-600' => ($status ?? '') !== $value])>{{ $name }}</a>
                    @endforeach
                </div>
            </div>
            @if ($status)
                <input type="hidden" name="status" value="{{ $status }}">
            @endif
            <label class="flex flex-col gap-1.5 text-xs font-semibold tracking-wide text-muted uppercase">
                Per page
                <select name="per_page" onchange="{{ $submit }}" class="{{ $control }} text-ink normal-case">
                    @foreach ($perPageOptions as $option)
                        <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </label>
            <noscript><button type="submit" class="h-9 rounded-lg bg-brand-600 px-3 text-xs font-semibold text-white">Apply</button></noscript>
        </form>

        @include('sms-reminders._sending')
        @endif

        <x-panel title="Customers" icon="users" bodyClass="p-0" :tinted="false">
            <x-slot:badges>
                <span class="rounded-full bg-white px-2.5 py-0.5 text-xs font-semibold text-brand-700 shadow-sm tabular-nums">{{ number_format($rows->total()) }}</span>
            </x-slot:badges>
            @if ($rows->isNotEmpty() && $isToday)
                <x-slot:actions>
                    @php($toChange = [1 => $counts['excluded'], 0 => $counts['toSend']])
                    @php($pageIds = $rows->hasPages() ? $rows->getCollection()->filter->isChangeable()->pluck('id') : collect())
                    @foreach ([[1, 'Tick page', true], [0, 'Untick page', true], [1, 'Tick all', false], [0, 'Untick all', false]] as [$include, $label, $onlyPage])
                        @continue($onlyPage ? $pageIds->isEmpty() : ! $craId)
                        <form method="POST" action="{{ route('sms-reminders.bulk') }}"
                              @if (! $include && ! $onlyPage) onsubmit="return confirm(@js('Untick all '.number_format($toChange[0]).' customers, earlier days\' included? They stay on the list until ticked again. To text only some, use How many beside Send now instead.'))" @endif>
                            @csrf
                            @foreach ($onlyPage ? $pageIds : [] as $id)
                                <input type="hidden" name="ids[]" value="{{ $id }}">
                            @endforeach
                            <input type="hidden" name="date" value="{{ $day->toDateString() }}">
                            <input type="hidden" name="cra" value="{{ $craId }}">
                            <input type="hidden" name="include" value="{{ $include }}">
                            <button type="submit" class="h-8 rounded-lg border border-line bg-white px-3 font-semibold text-ink hover:border-brand-400 hover:text-brand-600">{{ $label }}{{ $onlyPage ? '' : ' · '.number_format($toChange[$include]) }}</button>
                        </form>
                    @endforeach
                </x-slot:actions>
            @endif

            @if ($rows->isEmpty())
                <p class="px-4 py-10 text-center text-sm text-muted">No customers due a reminder on this day{{ $status ? ' with this filter' : '' }}. The list is built every morning at 6:30.</p>
            @else
                <p class="border-b border-line px-4 py-2 text-xs text-muted">Untick a customer to hold their text: they stay on this list, and the call list, until you tick them again.</p>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[62rem] text-sm">
                        <thead class="bg-canvas/60 text-xs whitespace-nowrap text-muted">
                            <tr>
                                <th scope="col" class="w-10 px-4 py-2"><span class="sr-only">Text this customer</span></th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Customer</th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Orders · RTS</th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Product</th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Why today</th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Last texted</th>
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Type</th>
                                @if (! $craId)
                                    <th scope="col" class="px-2 py-2 text-left font-semibold">CRA</th>
                                @endif
                                <th scope="col" class="px-2 py-2 text-left font-semibold">Message</th>
                                <th scope="col" class="px-4 py-2 text-left font-semibold">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($rows as $reminder)
                                @php($ticked = in_array($reminder->status, [RestockReminder::PENDING, RestockReminder::QUEUED, RestockReminder::SENT], true))
                                <tr @class(['align-top', 'bg-canvas/50 text-muted' => ! $ticked])>
                                    <td class="px-4 py-3">
                                        @if ($isToday && in_array($reminder->phone_key, $doNotText, true))
                                        {{-- Replied STOP: unticked; ticking (after a confirm) lets them be texted again --}}
                                        <form method="POST" action="{{ route('sms-reminders.conversations.allow', $reminder->phone_key) }}">
                                            @csrf
                                            <input type="checkbox" data-sms-allow="{{ $reminder->customer_name }}" aria-label="Text {{ $reminder->customer_name }} again" class="size-4.5 cursor-pointer rounded accent-brand-600">
                                        </form>
                                        @else
                                        <form method="POST" action="{{ route('sms-reminders.update', $reminder) }}">
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="include" value="{{ $ticked ? 0 : 1 }}">
                                            <input type="checkbox" @checked($ticked) @disabled(! $reminder->isChangeable() || ! $isToday) onchange="{{ $submit }}"
                                                   aria-label="Include {{ $reminder->customer_name }} in the reminder texts" class="size-4.5 cursor-pointer rounded accent-brand-600 disabled:cursor-not-allowed">
                                        </form>
                                        @endif
                                    </td>
                                    <td class="px-2 py-3">
                                        <p class="font-semibold text-ink">{{ $reminder->customer_name ?: 'No name' }}</p>
                                        <p class="text-xs text-muted tabular-nums">{{ \App\Models\CallRecording::dialNumber($reminder->phone_number) }}</p>
                                        <p class="mt-1 flex flex-wrap gap-1.5">
                                            <a href="{{ route('sms-reminders.conversations.index', ['phone' => $reminder->phone_key, 'show' => 'all']) }}" class="text-xs font-semibold text-brand-600 hover:underline">Conversation</a>
                                        </p>
                                    </td>
                                    @php($stat = $orderStats[$reminder->phone_key] ?? null)
                                    <td class="px-2 py-3 text-xs">
                                        @if ($stat && $stat->orders > 0)
                                            @if ($stat->isHighRts())
                                                <span class="mb-1 inline-block rounded-full bg-coral/15 px-2.5 py-0.5 font-bold text-coral-700">High RTS</span>
                                            @endif
                                            <p class="whitespace-nowrap text-ink">{{ $stat->orders }} {{ str('order')->plural($stat->orders) }}{{ $stat->gap_days ? ' · every ~'.$stat->gap_days.' days' : ' · ₱'.number_format($stat->spent) }}</p>
                                            <p class="whitespace-nowrap text-muted">last {{ $stat->last_ordered_on?->format('M j, Y') }}</p>
                                            @php($rts = $stat->rtsPercent())
                                            <p class="mt-1 whitespace-nowrap">
                                                <span @class(['rounded-md px-1.5 font-bold tabular-nums', 'bg-canvas text-ink' => $stat->returned === 0, 'bg-[#fbeccd] text-[#7a4d00]' => $stat->returned > 0 && ! $stat->isHighRts(), 'bg-coral/15 text-coral-700' => $stat->isHighRts()])>RTS {{ $rts }}%</span>
                                                <span class="text-muted">{{ $stat->returned }} of {{ $stat->orders }} returned{{ $stat->returned > 0 && $stat->orders < \App\Models\CustomerOrderStat::RTS_FROM_ORDERS ? ' · under 3 orders, not used' : '' }}</span>
                                            </p>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="px-2 py-3">{{ $reminder->products }}</td>
                                    @php([$whyLabel, $whyDetail] = $reminder->why())
                                    <td class="px-2 py-3">
                                        <span @class(['rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap', 'bg-canvas text-ink' => ! $reminder->isFollowUp(), 'bg-brand-50 text-brand-700' => $reminder->isFollowUp()])>{{ $whyLabel }}</span>
                                        <p class="mt-1 text-xs text-muted">{{ $whyDetail }}</p>
                                        @if ($reminder->note)<p class="text-xs text-muted">Note: {{ $reminder->note }}</p>@endif
                                    </td>
                                    <td class="px-2 py-3 text-xs whitespace-nowrap text-muted">{{ isset($lastTexted[$reminder->phone_key]) ? \Carbon\Carbon::parse($lastTexted[$reminder->phone_key])->timezone($tz)->format('M j') : '—' }}</td>
                                    <td class="px-2 py-3 whitespace-nowrap">{{ $reminder->customerTypeLabel() }}</td>
                                    @if (! $craId)
                                        <td class="px-2 py-3 whitespace-nowrap">{{ $reminder->cra?->displayName() ?? 'No CRA' }}</td>
                                    @endif
                                    <td class="max-w-md space-y-1.5 px-2 py-3">
                                        <details>
                                            <summary class="cursor-pointer text-xs font-semibold text-brand-600 hover:underline">{{ $reminder->status === RestockReminder::SENT ? 'What was sent' : 'Preview' }}</summary>
                                            <p class="mt-1.5 rounded-lg bg-canvas px-3 py-2 text-xs leading-relaxed text-ink">{{ $reminder->preview }}</p>
                                        </details>
                                        @if ($reminder->cra && ! in_array($reminder->phone_key, $doNotText, true))
                                            {{-- A follow-up typed by hand: sent right away from the customer's CRA's phone --}}
                                            <details>
                                                <summary class="inline-flex h-7 cursor-pointer list-none items-center gap-1 rounded-full bg-brand-50 px-2.5 text-xs font-semibold text-brand-700 hover:bg-brand-100 [&::-webkit-details-marker]:hidden">
                                                    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 5h16v11H8l-4 4z"/></svg>
                                                    Text
                                                </summary>
                                                <form method="POST" action="{{ route('sms-reminders.text', $reminder) }}" class="mt-2 space-y-2"
                                                      data-text-form data-fill="{{ json_encode(['{first_name}' => $reminder->firstName() ?: 'po', '{product}' => $reminder->productsPhrase(), '{run_out_date}' => $reminder->runOutPhrase(), '{cra_name}' => $reminder->cra->smsName()]) }}">
                                                    @csrf
                                                    <label class="flex flex-col gap-1 text-[0.6875rem] font-semibold text-muted">
                                                        Template
                                                        @php($rowTemplates = $textTemplates->where('user_id', $reminder->user_id))
                                                        <select data-text-template class="h-8 rounded-lg border border-line bg-white px-2 text-xs font-normal text-ink">
                                                            @if ($rowTemplates->contains('purpose', \App\Models\SmsTemplate::FOLLOW_UP))
                                                                <optgroup label="Follow-ups">
                                                                    @foreach ($rowTemplates->where('purpose', \App\Models\SmsTemplate::FOLLOW_UP) as $option)
                                                                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                                                                    @endforeach
                                                                </optgroup>
                                                            @endif
                                                            <optgroup label="Reminders">
                                                                @foreach ($rowTemplates->where('purpose', \App\Models\SmsTemplate::REMINDER) as $option)
                                                                    <option value="{{ $option->id }}" @selected($reminder->template_choice === $option->id)>{{ $option->name }}</option>
                                                                @endforeach
                                                                <option value="default" @selected($reminder->template_choice === null)>Built-in default</option>
                                                            </optgroup>
                                                            <option value="">Write my own</option>
                                                        </select>
                                                    </label>
                                                    <label class="sr-only" for="text-{{ $reminder->id }}">Text to {{ $reminder->customer_name }}</label>
                                                    <textarea id="text-{{ $reminder->id }}" name="message" rows="4" required maxlength="480"
                                                              class="field-sizing-content min-h-20 max-h-80 w-full min-w-[18rem] rounded-lg border border-line bg-white px-3 py-2 text-xs leading-relaxed text-ink focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ app(\App\Services\RestockReminders::class)->messageFor($reminder) }}</textarea>
                                                    <div class="flex items-center justify-between gap-2">
                                                        <span class="text-[0.6875rem] text-muted">From {{ $reminder->cra->displayName() }}'s phone, right away</span>
                                                        <button type="submit" class="h-8 rounded-lg bg-brand-600 px-3 text-xs font-semibold text-white hover:bg-brand-700">Send</button>
                                                    </div>
                                                </form>
                                            </details>
                                        @endif
                                        @if ($reminder->manual_messages_count)
                                            <p class="text-xs text-muted">Followed up {{ $reminder->manual_messages_count === 1 ? 'once' : $reminder->manual_messages_count.' times' }} · last {{ \Carbon\Carbon::parse($reminder->manual_messages_max_sent_at)->timezone($tz)->format('M j, g:i A') }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-block rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap {{ $reminder->statusClasses() }}">{{ $reminder->statusLabel() }}</span>
                                        @if ($reminder->status === RestockReminder::FAILED)
                                            <p class="mt-1 text-xs text-coral-700">It may have gone out: check the phone before ticking it again.</p>
                                        @endif
                                        @if ($reminder->isCarriedOverTo($day))
                                            <p class="mt-1 text-xs text-muted">Carried over from {{ $reminder->remind_on->format('M j') }}</p>
                                        @endif
                                        @if ($reminder->sent_at)
                                            <p class="mt-1 text-xs text-muted">{{ $reminder->sent_at->timezone($tz)->format('g:i A') }}</p>
                                        @elseif ($reminder->status === RestockReminder::EXCLUDED && $isToday)
                                            <form method="POST" action="{{ route('sms-reminders.update', $reminder) }}" class="mt-1">
                                                @csrf @method('PATCH')
                                                <input type="hidden" name="include" value="0">
                                                <label class="sr-only" for="reason-{{ $reminder->id }}">Why left out</label>
                                                <select id="reason-{{ $reminder->id }}" name="reason" onchange="{{ $submit }}" class="h-8 rounded-lg border border-line bg-white px-2 text-xs text-ink">
                                                    @foreach (RestockReminder::EXCLUDE_REASONS as $reason)
                                                        <option @selected($reminder->excluded_reason === $reason)>{{ $reason }}</option>
                                                    @endforeach
                                                </select>
                                            </form>
                                        @elseif ($reminder->error)
                                            <p class="mt-1 max-w-[14rem] text-xs text-muted">{{ $reminder->error }}</p>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($rows->hasPages())
                    <div class="border-t border-line px-4 py-3">{{ $rows->links() }}</div>
                @endif
            @endif
        </x-panel>
    </div>

    @if ($textTemplates->isNotEmpty() || $rows->isNotEmpty())
        <script>
            // The Text button's template dropdown: fills the box with the template for that customer (still editable).
            (() => {
                const templates = @json($textTemplates->mapWithKeys(fn ($template) => [$template->id => ['body' => $template->body, 'followUp' => $template->isFollowUp()]]));
                const defaultBody = @js(config('sms_reminders.default_body'));
                const optOut = @js(config('sms_reminders.opt_out_line'));

                document.querySelectorAll('[data-text-form]').forEach((form) => {
                    const values = JSON.parse(form.dataset.fill);
                    const box = form.querySelector('textarea');
                    form.querySelector('[data-text-template]').addEventListener('change', (event) => {
                        const choice = event.target.value;
                        if (choice === '') {
                            box.value = '';
                        } else {
                            const template = choice === 'default' ? { body: defaultBody, followUp: false } : templates[choice];
                            let text = Object.entries(values).reduce((body, [placeholder, value]) => body.replaceAll(placeholder, value), template.body).trim();
                            // Reminder texts always carry the opt-out line, as when they're sent automatically.
                            if (!template.followUp && !/stop/i.test(text)) text = `${text} ${optOut}`;
                            box.value = text;
                        }
                        box.focus();
                    });
                });
            })();
        </script>
    @endif
</x-dynamic-component>
