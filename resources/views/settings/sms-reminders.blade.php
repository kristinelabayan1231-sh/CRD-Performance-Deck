@php($control = 'h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')

<x-layouts.settings title="SMS Reminders">
    @if ($errors->any())
        <div role="alert" class="mb-4 rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
    @endif
    @if (session('status'))
        <div role="status" class="mb-4 rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
    @endif

    @can('sms_ai.manage')
    {{-- The AI follow-up agent: which trackers it works on, what it answers on its own, the monthly spend limit --}}
    <form method="POST" action="{{ route('settings.sms-reminders.ai') }}" class="mb-4 space-y-4 rounded-xl bg-white p-4 shadow-sm">
        @csrf @method('PUT')
        <div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-semibold">AI follow-up agent</h2>
                <a href="{{ route('settings.sms-reminders.ai-flow.index') }}" class="inline-flex h-9 items-center rounded-lg bg-ink px-3.5 text-sm font-semibold text-white hover:bg-black">AI conversation flow →</a>
            </div>
            <p class="text-sm text-muted">For each CRA turned on (CRA shifts, below), the AI sends her follow-ups and answers replies every day from {{ \App\Support\SmsAiSettings::timeLabel(\App\Support\SmsAiSettings::hours()['from']) }} to {{ \App\Support\SmsAiSettings::timeLabel(\App\Support\SmsAiSettings::hours()['until']) }}, signed with her name in texts, takes orders by text and sorts each customer. Where it's on, it replaces Send automatically and the sending windows for that tracker. On now for: {{ $ai['cras']->isEmpty() ? 'no CRA yet' : $ai['cras']->join(', ') }}.</p>
            @unless ($ai['hasKey'])
                <p class="mt-2 text-sm font-semibold">No Claude API key yet: set ANTHROPIC_API_KEY on the server. Until then the agent stays off and replies go by the rules.</p>
            @endunless
        </div>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach (['exclusive' => ['Exclusive Lead Tracker', 'All CRAs are here now.'], 'segmentation' => ['Segmentation Tracker', 'Off by default: no CRA is on Segmentation now. Its texts keep the schedule.']] as $tracker => [$name, $hint])
                <label @class(['flex items-start gap-3 rounded-xl border p-3 text-sm', 'border-brand-400 bg-brand-50' => $ai[$tracker], 'border-line' => ! $ai[$tracker]])>
                    <input type="hidden" name="{{ $tracker }}" value="0">
                    <input type="checkbox" name="{{ $tracker }}" value="1" @checked($ai[$tracker]) class="mt-0.5 size-4.5 rounded accent-brand-600">
                    <span><span class="font-semibold">{{ $name }}</span><span class="block text-xs text-muted">{{ $hint }}</span></span>
                </label>
            @endforeach
        </div>
        <fieldset class="grid gap-1.5">
            <legend class="mb-1 text-sm font-semibold">What the AI answers on its own</legend>
            @foreach (\App\Support\SmsAiSettings::AUTO as $key => $label)
                <label class="flex items-center gap-2.5 text-sm">
                    <input type="checkbox" name="auto[]" value="{{ $key }}" @checked(in_array($key, $ai['auto'], true)) class="size-4.5 rounded accent-brand-600">
                    {{ $label }}
                </label>
            @endforeach
            <p class="text-xs text-muted">Always the CRA's: any product question (how to take it, ingredients, delivery, health), prices or discounts outside her promos, complaints, refunds and missing orders. The AI only says the personal order assistant will reach out. A reply left off here waits for the CRA unanswered.</p>
        </fieldset>
        <div class="flex flex-wrap items-end gap-4">
            <label class="flex flex-col gap-1.5 text-sm font-semibold">
                Monthly AI spend limit (USD)
                <input type="number" name="monthly_limit_usd" value="{{ $ai['limit'] }}" min="0" max="1000" step="1" required class="{{ $control }} w-36 font-normal">
            </label>
            <p class="pb-2.5 text-sm text-muted">This month: <span class="font-semibold text-ink">${{ number_format($ai['spent'], 2) }}</span> · model {{ $ai['model'] }} · at the limit the AI stops until next month and replies go by the rules.</p>
            <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save</button>
        </div>
    </form>

    {{-- CRA shifts: which CRAs the AI agent works for, and when each one's Ready to order calls are due --}}
    <form method="POST" action="{{ route('settings.sms-reminders.shifts') }}" id="cra-shifts" class="mb-4 space-y-3 rounded-xl bg-white p-4 shadow-sm">
        @csrf @method('PUT')
        <div>
            <h2 class="text-base font-semibold">CRA shifts</h2>
            <p class="text-sm text-muted">The AI agent works every day from {{ \App\Support\SmsAiSettings::timeLabel(\App\Support\SmsAiSettings::hours()['from']) }} to {{ \App\Support\SmsAiSettings::timeLabel(\App\Support\SmsAiSettings::hours()['until']) }} for each CRA ticked here, whatever her shift. The shift times her waiting customers: a YES or a reply handed to her rings again after {{ \App\Services\HandOverClock::ringAgainMinutes() }} minutes of her shift, and after {{ \App\Services\HandOverClock::teamMinutes() }} it is overdue and goes to the supervisors below.</p>
        </div>
        @error('shifts')
            <p role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-3 py-2 text-sm text-coral-700">{{ $message }}</p>
        @enderror
        <div class="overflow-x-auto rounded-lg border border-line">
            <table class="w-full min-w-[36rem] text-sm">
                <thead class="bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                    <tr><th scope="col" class="px-3 py-2">CRA</th><th scope="col" class="px-3 py-2">Shift starts</th><th scope="col" class="px-3 py-2">Shift ends</th><th scope="col" class="px-3 py-2">AI agent</th></tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($shiftCras as $shiftCra)
                        <tr>
                            <th scope="row" class="px-3 py-2 text-left font-semibold">{{ $shiftCra->displayName() }}</th>
                            <td class="px-3 py-2"><label class="sr-only" for="shift-start-{{ $shiftCra->id }}">{{ $shiftCra->displayName() }}'s shift starts</label>
                                <input type="time" id="shift-start-{{ $shiftCra->id }}" name="shifts[{{ $shiftCra->id }}][start]" required value="{{ old('shifts.'.$shiftCra->id.'.start', $shiftCra->shift_start ?: $defaultShift[0]) }}" class="{{ $control }} w-36 font-normal"></td>
                            <td class="px-3 py-2"><label class="sr-only" for="shift-end-{{ $shiftCra->id }}">{{ $shiftCra->displayName() }}'s shift ends</label>
                                <input type="time" id="shift-end-{{ $shiftCra->id }}" name="shifts[{{ $shiftCra->id }}][end]" required value="{{ old('shifts.'.$shiftCra->id.'.end', $shiftCra->shift_end ?: $defaultShift[1]) }}" class="{{ $control }} w-36 font-normal"></td>
                            <td class="px-3 py-2">
                                <label class="flex items-center gap-2">
                                    <input type="hidden" name="shifts[{{ $shiftCra->id }}][ai]" value="0">
                                    <input type="checkbox" name="shifts[{{ $shiftCra->id }}][ai]" value="1" @checked(old('shifts.'.$shiftCra->id.'.ai', $shiftCra->sms_ai_enabled)) class="size-4.5 rounded accent-brand-600">
                                    On
                                </label>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save shifts</button>
            <span class="text-xs text-muted">A CRA with no shift set uses {{ \App\Support\SmsAiSettings::timeLabel($defaultShift[0]) }} – {{ \App\Support\SmsAiSettings::timeLabel($defaultShift[1]) }}.</span>
        </div>
    </form>
    @endcan

    <form method="POST" action="{{ route('settings.sms-reminders.update') }}" class="mb-4 space-y-4 rounded-xl bg-white p-4 shadow-sm">
        @csrf @method('PUT')
        <div>
            <h2 class="text-base font-semibold">Restock texts</h2>
            <p class="text-sm text-muted">Every morning at 6:30 (and again at 8:40) the app lists the customers on each CRA's tracker list for the day, one text each. Texts go out from the CRA's own phone (MacroDroid), one a minute, only in the sending windows; the daily limit is shared between the windows, each half list texts and half follow-ups (a kind with nothing waiting leaves its half to the other). What isn't sent carries over to the next day and goes first. Below is the default schedule; each CRA can set her own in SMS Reminders → Schedule, or you can set it for her under CRA phones.</p>
            <p class="mt-2 rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-ink">For CRAs with the AI agent on, the AI sends during their shift instead; these times apply only when the AI is off or can't answer.</p>
        </div>
        <label class="flex items-center gap-2.5 text-sm font-semibold">
            <input type="hidden" name="enabled" value="0">
            <input type="checkbox" name="enabled" value="1" @checked($enabled) class="size-4.5 rounded accent-brand-600">
            Send restock texts
        </label>
        <div class="flex flex-wrap items-end gap-4">
            <label class="flex flex-col gap-1.5 text-sm font-semibold">
                Default send time
                <input type="time" name="send_time" value="{{ $sendTime }}" required class="{{ $control }} font-normal">
            </label>
            <label class="flex flex-col gap-1.5 text-sm font-semibold">
                Most texts per phone a day
                <input type="number" name="daily_cap" value="{{ $dailyCap }}" min="1" max="1000" required class="{{ $control }} w-36 font-normal">
            </label>
        </div>
        <label class="flex flex-col gap-1.5 text-sm font-semibold">
            Text for customers whose product already ran out
            <span class="text-xs font-normal text-muted">Sent in place of the built-in default when the out-of-stock date has passed (the tracker runs about a month behind, leftovers more), so no "malapit na maubos" or old date. A CRA with their own reminder template gets that template instead. Can use {{ implode(', ', array_diff(array_keys(config('sms_reminders.placeholders')), ['{run_out_date}'])) }}. Leave blank for the built-in text.</span>
            <textarea name="overdue_body" rows="3" maxlength="480" class="rounded-lg border border-line bg-white px-3 py-2 text-sm font-normal focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('schedule_for') ? $overdueBody : old('overdue_body', $overdueBody) }}</textarea>
        </label>
        <label class="flex flex-col gap-1.5 text-sm font-semibold">
            First text with promos
            <span class="text-xs font-normal text-muted">Goes to first-time buyers and customers who ran out {{ config('sms_reminders.lapsed_days') }}+ days ago when their CRA has promos in effect for the product but no "First text with promos" of her own. {promos} lists all her promos in effect, numbered (e.g. "1) 2 + 1 free - P899"); the AI takes the number they reply. Usually goes as 2 SMS. Can also use {first_name}, {product}, {cra_name}. Leave blank for the built-in text.</span>
            <textarea name="first_promo_body" rows="3" maxlength="480" class="rounded-lg border border-line bg-white px-3 py-2 text-sm font-normal focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('schedule_for') ? $firstPromoBody : old('first_promo_body', $firstPromoBody) }}</textarea>
        </label>
        <fieldset class="flex flex-col gap-1.5">
            <legend class="text-sm font-semibold">Customers waiting over {{ \App\Services\HandOverClock::teamMinutes() }} min go to</legend>
            <p class="text-xs text-muted">A YES or a reply the AI handed to a CRA, nothing done for {{ \App\Services\HandOverClock::teamMinutes() }} minutes of her shift (no call, text, order or Mark answered). Their bell rings with the customer and CRA, and they can Remind CRA from Ready to order or Conversations. The CRA's own bell already rang again at {{ \App\Services\HandOverClock::ringAgainMinutes() }} min.</p>
            <input type="hidden" name="escalation_shown" value="1">
            <div class="flex flex-wrap gap-x-5 gap-y-2">
                @foreach ($escalationUsers as $escalationUser)
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="escalate_to[]" value="{{ $escalationUser->id }}" @checked(in_array($escalationUser->id, old('escalate_to', $escalateTo))) class="size-4.5 rounded accent-brand-600">
                        {{ $escalationUser->displayName() }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <fieldset class="flex flex-wrap items-end gap-4">
            <legend class="mb-1.5 text-sm font-semibold">Default sending windows</legend>
            @foreach (['Morning', 'Afternoon'] as $index => $name)
                @php($window = $windows[$index] ?? ['from' => '', 'until' => ''])
                <div class="flex flex-col gap-1.5">
                    <span class="text-xs font-semibold tracking-wide text-muted uppercase">{{ $name }}{{ $index ? ' (optional)' : '' }}</span>
                    <div class="flex items-center gap-1.5">
                        <input type="time" name="windows[{{ $index }}][from]" value="{{ old('schedule_for') ? $window['from'] : old("windows.$index.from", $window['from']) }}" @required($index === 0) aria-label="{{ $name }} from" class="{{ $control }}">
                        <span class="text-sm text-muted">to</span>
                        <input type="time" name="windows[{{ $index }}][until]" value="{{ old('schedule_for') ? $window['until'] : old("windows.$index.until", $window['until']) }}" @required($index === 0) aria-label="{{ $name }} until" class="{{ $control }}">
                    </div>
                </div>
            @endforeach
            <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save</button>
        </fieldset>
        <p class="text-xs text-muted">The default send time, windows and every day apply to CRAs who turned on automatic sending and haven't set their own schedule; their texts start in the next window from then. The daily limit applies to every phone. One text a minute means a 2½-hour window sends up to 150 per phone, so make each window long enough for its share of the daily limit (300 over two windows = 150 each). Don't raise the limit far past 300: the telco may flag a SIM as spam. Leave the afternoon times blank for one window only.</p>
    </form>

    <section class="mb-4 overflow-hidden rounded-xl bg-white shadow-sm">
        <div class="border-b border-line px-4 py-4">
            <h2 class="text-base font-semibold">CRA phones</h2>
            <p class="text-sm text-muted">Uses each CRA's phone link and upload token from <a href="{{ route('settings.call-recordings.index') }}" class="font-semibold text-brand-600 hover:underline">Settings → Call Recordings</a>. Each phone needs two MacroDroid macros. Nothing is sent from a phone until it's ready: mark it ready once it sends texts (a test text below), or it becomes ready by itself when it confirms a text.</p>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-muted">
                <li><span class="font-semibold text-ink">Send reminder</span>: Webhook trigger with the identifier <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">{{ config('sms_reminders.webhook_identifier') }}</code>, then Send SMS to <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">number</code> with <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">message</code>, and optionally HTTP Request <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">POST {{ $sentUrl }}</code> with <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">ref</code> (from the webhook), header <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">Authorization: Bearer &lt;upload token&gt;</code>, so each text counts as sent only when the phone confirms it went out.</li>
                <li><span class="font-semibold text-ink">Forward replies</span>: SMS Received trigger, then HTTP Request <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">POST {{ $replyUrl }}</code> with <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">number</code> and <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">message</code>, header <code class="rounded bg-canvas px-1 py-0.5 text-xs text-ink">Authorization: Bearer &lt;upload token&gt;</code>.</li>
            </ul>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[52rem] text-left text-sm">
                <thead class="bg-canvas/60 text-xs tracking-wide text-muted uppercase">
                    <tr>
                        <th class="px-4 py-3 font-semibold">CRA</th>
                        <th class="px-4 py-3 font-semibold">Send reminder link</th>
                        <th class="px-4 py-3 font-semibold">Upload token</th>
                        <th class="px-4 py-3 font-semibold">Ready for texts</th>
                        <th class="px-4 py-3 font-semibold">Automatic texts</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($cras as $row)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $row['cra']->displayName() }}</td>
                            <td class="px-4 py-3">
                                @if ($row['link'])
                                    <code class="text-xs break-all">{{ $row['link'] }}</code>
                                @else
                                    <span class="text-coral-700">No phone link</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">{{ $row['hasToken'] ? 'Set' : 'Not made yet' }}</td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($row['cra']->sms_confirmed_at)
                                        <span class="text-[#11734b]">Yes{{ $row['cra']->sms_marked_ready_by ? ', marked by hand' : ', phone confirms texts' }}</span>
                                    @else
                                        <span class="text-coral-700">Not yet</span>
                                    @endif
                                    <form method="POST" action="{{ route('settings.sms-reminders.ready', $row['cra']) }}">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="ready" value="{{ $row['cra']->sms_confirmed_at ? 0 : 1 }}">
                                        <button type="submit" class="rounded-lg border border-line px-2.5 py-1 text-xs font-semibold hover:border-brand-400 hover:text-brand-600">{{ $row['cra']->sms_confirmed_at ? 'Mark not ready' : 'Mark ready' }}</button>
                                    </form>
                                </div>
                                {{-- Pause until a day: nothing is sent from the phone before then; it sends again on that day by itself. --}}
                                @if ($row['cra']->smsPaused())
                                    <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                                        <span class="font-semibold text-coral-700">Paused until {{ $row['cra']->sms_paused_until->format('M j') }}</span>
                                        <form method="POST" action="{{ route('settings.sms-reminders.pause', $row['cra']) }}">
                                            @csrf @method('PATCH')
                                            <button type="submit" class="rounded-lg border border-line px-2.5 py-1 font-semibold hover:border-brand-400 hover:text-brand-600">Resume now</button>
                                        </form>
                                    </div>
                                @else
                                    <form method="POST" action="{{ route('settings.sms-reminders.pause', $row['cra']) }}" class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                                        @csrf @method('PATCH')
                                        <label class="text-muted" for="pause-{{ $row['cra']->id }}">Pause until</label>
                                        <input id="pause-{{ $row['cra']->id }}" type="date" name="paused_until" required min="{{ \App\Support\WorkingDate::realToday()->addDay()->toDateString() }}" class="rounded-lg border border-line px-2 py-1">
                                        <button type="submit" class="rounded-lg border border-line px-2.5 py-1 font-semibold hover:border-brand-400 hover:text-brand-600">Pause</button>
                                    </form>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <details class="group/schedule" @if ($errors->any() && (int) old('schedule_for') === $row['cra']->id) open @endif>
                                    <summary class="flex cursor-pointer list-none flex-col gap-0.5 [&::-webkit-details-marker]:hidden">
                                        <span @class(['font-semibold', 'text-[#11734b]' => $row['cra']->sms_auto_send, 'text-muted' => ! $row['cra']->sms_auto_send])>{{ $row['cra']->sms_auto_send ? 'On' : 'Off' }} · {{ $row['schedule']['custom'] ? 'own schedule' : 'default' }}</span>
                                        <span class="text-xs text-muted">{{ $row['scheduleLabel'] }}</span>
                                        <span class="text-xs font-semibold text-brand-600 group-open/schedule:hidden">Change</span>
                                    </summary>
                                    <div class="mt-3 w-[34rem] max-w-[80vw]">
                                        @include('sms-reminders._schedule-form', [
                                            'action' => route('settings.sms-reminders.schedule', $row['cra']),
                                            'cra' => $row['cra'],
                                            'schedule' => $row['schedule'],
                                            'default' => $default,
                                        ])
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <form method="POST" action="{{ route('settings.sms-reminders.test') }}" class="space-y-3 rounded-xl bg-white p-4 shadow-sm">
        @csrf
        <div>
            <h2 class="text-base font-semibold">Send a test text</h2>
            <p class="text-sm text-muted">Sends one text from a CRA's phone to the number you type, to check the "Send reminder" macro. Reply YES to it to check the "Forward replies" macro.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <label class="flex flex-col gap-1.5 text-sm font-semibold">
                From
                <select name="cra" required class="{{ $control }} font-normal">
                    @foreach ($cras as $row)
                        <option value="{{ $row['cra']->id }}" @selected((int) old('cra') === $row['cra']->id)>{{ $row['cra']->displayName() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1.5 text-sm font-semibold">
                To number
                <input type="tel" name="number" value="{{ old('number') }}" required placeholder="0917 123 4567" class="{{ $control }} font-normal">
            </label>
            <button type="submit" class="h-10 rounded-lg border border-brand-200 bg-white px-4 text-sm font-semibold text-brand-700 hover:border-brand-400">Send test text</button>
        </div>
    </form>
</x-layouts.settings>
