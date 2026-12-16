{{-- The Exclusive Lead Tracker's "Texts sent" strip, the same on each of its screens (SmsTextsStrip::for): the CRA's
     texts on the day picked, sent of the limit split first texts / follow-ups / AI replies; the sending controls of
     the old sending bar on today; then the tiles and, for supervisors, the same figures By CRA. Needs $strip.
     The gold marks are inline: the dark theme turns gold fills into a dark tint, right for panels but not for a bar or dot. --}}
@php
    ['bar' => $sendBar, 'figures' => $fig, 'isToday' => $stripToday, 'day' => $stripDay, 'byCra' => $stripByCra] = $strip;
    $barCra = $sendBar['cra'];
    $barCounts = $sendBar['counts'];
    $canSend = $barCounts['toSend'] - $barCounts['queued'];
    $viewAll = auth()->user()->can('sms_reminders.view_all');
    $craParam = $viewAll ? $barCra->id : null;
    $schedule = \App\Support\SmsSettings::scheduleFor($barCra);
    $cap = \App\Support\SmsSettings::dailyCap();
    $share = fn (int $part) => $fig['limit'] > 0 ? min(100, $part / $fig['limit'] * 100) : 0;
    $ordinal = fn (int $n) => $n.match ($n) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
    $tile = 'grid content-start gap-0.5 border-line px-4 py-3 hover:bg-canvas/60';
    $phoneLabel = fn (array $phone) => match ($phone['state']) {
        'unlinked' => 'No phone link', 'not_ready' => 'Not marked ready',
        'failing' => 'Not confirming since '.$phone['since']->format($phone['since']->isToday() ? 'g:i A' : 'M j, g:i A'),
        default => 'Confirming',
    };
@endphp
<section aria-label="Texts sent" class="mb-3 overflow-hidden rounded-2xl border border-line bg-white">
    <div class="flex flex-wrap items-center gap-x-5 gap-y-3 px-4 py-3">
        <div class="shrink-0">
            <p class="text-xs font-semibold text-muted">Texts sent {{ $stripToday ? 'today' : 'on '.$stripDay->format('M j') }}</p>
            <p class="font-display text-2xl leading-tight font-extrabold tabular-nums">{{ number_format($fig['sent']) }} <span class="font-sans text-sm font-semibold text-muted">of {{ number_format($fig['limit']) }} limit</span></p>
        </div>
        {{-- Sent by kind, out of the day's limit --}}
        <div class="flex h-2.5 min-w-40 flex-1 overflow-hidden rounded-full bg-line" role="img" aria-label="{{ number_format($fig['first']) }} first texts, {{ number_format($fig['followUps']) }} follow-ups, {{ number_format($fig['ai']) }} AI replies">
            <span class="h-full" style="width: {{ $share($fig['first']) }}%; background-color: #ffc21a" title="First texts"></span>
            <span class="h-full bg-teal" style="width: {{ $share($fig['followUps']) }}%" title="Follow-ups"></span>
            <span class="h-full bg-violet" style="width: {{ $share($fig['ai']) }}%" title="AI replies"></span>
        </div>

        @if ($stripToday)
            {{-- Sending: automatic sending, the windows, the limit, Stop and Send now (as on Today's texts) --}}
            <div class="flex flex-wrap items-center justify-end gap-2">
                <form method="POST" action="{{ route('sms-reminders.auto-send') }}" class="flex items-center gap-2">
                    @csrf @method('PUT')
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <input type="hidden" name="on" value="{{ $barCra->sms_auto_send ? 0 : 1 }}">
                    <button type="submit" role="switch" aria-checked="{{ $barCra->sms_auto_send ? 'true' : 'false' }}" aria-label="Send automatically every day"
                            title="{{ $barCra->sms_auto_send ? 'Sends automatically: '.\App\Support\SmsSettings::scheduleLabel($barCra) : 'Automatic sending off' }}"
                            @class(['relative h-7 w-12 shrink-0 rounded-full transition', 'bg-teal' => $barCra->sms_auto_send, 'bg-line' => ! $barCra->sms_auto_send])>
                        <span @class(['absolute top-0.5 size-6 rounded-full bg-white shadow transition-all', 'left-[1.375rem]' => $barCra->sms_auto_send, 'left-0.5' => ! $barCra->sms_auto_send])></span>
                    </button>
                    <span class="text-xs font-semibold">Auto sending</span>
                </form>
                <span class="h-5 w-px bg-line" aria-hidden="true"></span>
                @foreach ($schedule['all_windows'] as $index => $window)
                    @php($windowOn = ! in_array($index, $schedule['windows_off'], true))
                    @if (count($schedule['all_windows']) > 1)
                        <form method="POST" action="{{ route('sms-reminders.window') }}">
                            @csrf @method('PUT')
                            <input type="hidden" name="cra" value="{{ $barCra->id }}">
                            <input type="hidden" name="window" value="{{ $index }}">
                            <input type="hidden" name="on" value="{{ $windowOn ? 0 : 1 }}">
                            <button type="submit" aria-pressed="{{ $windowOn ? 'true' : 'false' }}" title="{{ $windowOn ? 'On: turn this window off, all the texts go out in the other one' : 'Off: turn this window on' }}"
                                    @class(['h-8 rounded-full px-2.5 text-xs font-semibold whitespace-nowrap tabular-nums', 'bg-canvas text-ink hover:bg-line' => $windowOn, 'text-muted line-through hover:text-ink' => ! $windowOn])>{{ \App\Support\SmsSettings::windowsLabel([$window]) }}</button>
                        </form>
                    @else
                        <span class="text-xs font-semibold whitespace-nowrap tabular-nums">{{ \App\Support\SmsSettings::windowsLabel([$window]) }}</span>
                    @endif
                @endforeach
                <a href="{{ route('sms-reminders.schedule.index', $viewAll ? ['cra' => $barCra->id] : []) }}" title="Change the schedule" aria-label="Change the texting schedule"
                   class="grid size-8 place-items-center rounded-full text-muted hover:bg-canvas hover:text-ink">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path stroke-linecap="round" d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4 7 17M17 7l1.4-1.4"/></svg>
                </a>
                <span class="h-5 w-px bg-line" aria-hidden="true"></span>
                <form method="POST" action="{{ route('sms-reminders.daily-limit') }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <label class="flex items-center gap-1.5 text-xs font-semibold" title="Most texts this phone sends a day, up to {{ $cap }}">
                        Limit
                        <input type="number" name="daily_limit" min="1" max="{{ $cap }}" value="{{ \App\Support\SmsSettings::ownDailyLimit($barCra) }}" placeholder="{{ $cap }}" onchange="this.form.submit()"
                               class="h-8 w-16 rounded-lg border border-line bg-white px-2 text-sm font-semibold tabular-nums focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">
                    </label>
                </form>
                @if ($barCounts['queued'])
                    <form method="POST" action="{{ route('sms-reminders.stop') }}">
                        @csrf
                        <input type="hidden" name="cra" value="{{ $barCra->id }}">
                        <button type="submit" class="h-9 rounded-full border border-coral/50 bg-coral/10 px-3.5 text-xs font-semibold text-coral-700 hover:bg-coral/20">Stop {{ number_format($barCounts['queued']) }} queued</button>
                    </form>
                @endif
                {{-- Send now: how many, top of the list first --}}
                <form method="POST" action="{{ route('sms-reminders.send-now') }}" class="flex items-center">
                    @csrf
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <label class="sr-only" for="strip-send-limit">How many to send</label>
                    <input id="strip-send-limit" type="number" name="limit" min="1" max="{{ max(1, $canSend) }}" value="{{ $canSend ?: '' }}" required @disabled(! $canSend)
                           class="h-10 w-16 rounded-l-full border border-r-0 border-line bg-white pr-1 pl-3.5 text-sm font-semibold tabular-nums focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">
                    <button type="submit" @disabled(! $sendBar['enabled'] || ! $canSend || ! $sendBar['phoneReady'])
                            class="inline-flex h-10 items-center gap-2 rounded-r-full bg-ink pr-5 pl-4 text-sm font-semibold text-white transition hover:bg-black disabled:cursor-not-allowed disabled:opacity-50"
                            title="Texts from {{ $barCra->displayName() }}'s phone, top of the list first">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M22 2 11 13M22 2l-7 20-4-9-9-4z"/></svg>
                        Send now
                    </button>
                </form>
            </div>
        @endif
    </div>

    @if (! $sendBar['enabled'])
        <p class="border-t border-line px-4 py-2 text-xs text-muted">SMS Reminders is off: the list is built every morning, but no texts go out.</p>
    @elseif (! $sendBar['linked'])
        <p class="border-t border-line px-4 py-2 text-xs text-coral-700">{{ $barCra->displayName() }}'s phone link isn't set in Settings → Call Recordings.</p>
    @elseif (! $sendBar['phoneReady'])
        <p class="border-t border-line px-4 py-2 text-xs text-coral-700">{{ $barCra->displayName() }}'s phone isn't ready for texts yet: mark it ready in Settings → SMS Reminders once it sends a test text.</p>
    @endif

    {{-- The day at a glance: each tile opens its list --}}
    @php($textsUrl = fn (?string $status) => route('sms-reminders.index', array_filter(['status' => $status, 'cra' => $craParam, 'date' => $stripToday ? null : $stripDay->toDateString()])))
    <div class="grid grid-cols-2 border-t border-line sm:grid-cols-3 xl:grid-cols-6 [&>*]:border-b xl:[&>*]:border-b-0 xl:[&>*:not(:last-child)]:border-r">
        <a href="{{ $textsUrl('sent') }}" class="{{ $tile }}">
            <span class="flex items-center gap-1.5 text-xs font-semibold text-muted"><span class="size-2 rounded-full" style="background-color: #ffc21a" aria-hidden="true"></span>First texts</span>
            <span class="font-display text-xl font-bold tabular-nums">{{ number_format($fig['first']) }}</span>
            <span class="text-xs text-muted">new customers</span>
        </a>
        <a href="{{ $textsUrl('sent') }}" class="{{ $tile }}">
            <span class="flex items-center gap-1.5 text-xs font-semibold text-muted"><span class="size-2 rounded-full bg-teal" aria-hidden="true"></span>Follow-ups</span>
            <span class="font-display text-xl font-bold tabular-nums">{{ number_format($fig['followUps']) }}</span>
            <span class="text-xs text-muted">{{ $fig['followUpsByNumber'] ? collect($fig['followUpsByNumber'])->map(fn ($count, $number) => $ordinal($number).' '.number_format($count))->implode(' · ') : 'none yet' }}</span>
        </a>
        <a href="{{ route('sms-reminders.conversations.index', array_filter(['cra' => $craParam, 'filter' => 'ai'])) }}" class="{{ $tile }}">
            <span class="flex items-center gap-1.5 text-xs font-semibold text-muted"><span class="size-2 rounded-full bg-violet" aria-hidden="true"></span>AI replies</span>
            <span class="font-display text-xl font-bold tabular-nums">{{ number_format($fig['ai']) }}</span>
            <span class="text-xs text-muted">answers to customers</span>
        </a>
        <a href="{{ $textsUrl('send') }}" class="{{ $tile }}">
            <span class="text-xs font-semibold text-muted">In the queue</span>
            <span class="font-display text-xl font-bold tabular-nums">{{ $stripToday ? number_format($fig['queue']) : '—' }}</span>
            <span class="text-xs text-muted">{{ ! $stripToday ? 'today only' : ($fig['queue'] && $fig['goOutBy'] ? 'go out by '.$fig['goOutBy'] : 'nothing waiting') }}</span>
        </a>
        <a href="{{ $textsUrl('failed') }}" class="{{ $tile }}">
            <span class="text-xs font-semibold text-muted">Failed</span>
            <span @class(['font-display text-xl font-bold tabular-nums', 'text-coral-700' => $fig['failed'] > 0])>{{ number_format($fig['failed']) }}</span>
            <span class="text-xs text-muted">phone didn't confirm</span>
        </a>
        <a href="{{ route('sms-reminders.conversations.index', array_filter(['cra' => $craParam, 'day' => $stripToday ? null : $stripDay->toDateString()])) }}" class="{{ $tile }}">
            <span class="text-xs font-semibold text-muted">Replies in</span>
            <span class="font-display text-xl font-bold tabular-nums">{{ number_format($fig['repliesIn']) }}</span>
            <span class="text-xs text-muted">{{ $stripToday ? number_format($fig['needAnswer']).' need an answer' : 'customers who replied' }}</span>
        </a>
    </div>

    @if ($stripByCra)
        {{-- Supervisors: every exclusive CRA's texts, and whose phone isn't confirming --}}
        <details class="group border-t border-line">
            <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-2.5 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                <svg class="size-3.5 transition group-open:rotate-90" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                By CRA
                @php($failingPhones = collect($stripByCra)->where('phone.state', 'failing')->count())
                @if ($failingPhones)
                    <span class="rounded-full bg-coral/15 px-2 text-xs font-semibold text-coral-700">{{ $failingPhones }} {{ \Illuminate\Support\Str::plural('phone', $failingPhones) }} not confirming</span>
                @endif
            </summary>
            <div class="overflow-x-auto border-t border-line">
                <table class="w-full min-w-[46rem] text-left text-sm">
                    <thead class="bg-canvas text-[0.6875rem] tracking-wide text-muted uppercase">
                        <tr>
                            @foreach (['CRA', 'Sent', 'First texts', 'Follow-ups', 'AI replies', 'Queue', 'Failed', 'Phone'] as $heading)
                                <th scope="col" class="px-4 py-2 font-semibold">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($stripByCra as $row)
                            <tr>
                                <td class="px-4 py-2 font-semibold whitespace-nowrap">{{ $row['cra']->displayName() }}</td>
                                <td class="px-4 py-2 tabular-nums">{{ number_format($row['sent']) }} / {{ number_format($row['limit']) }}</td>
                                <td class="px-4 py-2 tabular-nums">{{ number_format($row['first']) }}</td>
                                <td class="px-4 py-2 tabular-nums">{{ number_format($row['followUps']) }}</td>
                                <td class="px-4 py-2 tabular-nums">{{ number_format($row['ai']) }}</td>
                                <td class="px-4 py-2 tabular-nums">{{ $stripToday ? number_format($row['queue']) : '—' }}</td>
                                <td @class(['px-4 py-2 tabular-nums', 'font-semibold text-coral-700' => $row['failed'] > 0])>{{ number_format($row['failed']) }}</td>
                                <td class="px-4 py-2">
                                    <span @class(['rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap',
                                        'bg-teal/15 text-teal-700' => $row['phone']['state'] === 'ok',
                                        'bg-coral/15 text-coral-700' => $row['phone']['state'] === 'failing',
                                        'bg-canvas text-muted' => in_array($row['phone']['state'], ['unlinked', 'not_ready'], true)])>{{ $phoneLabel($row['phone']) }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</section>
