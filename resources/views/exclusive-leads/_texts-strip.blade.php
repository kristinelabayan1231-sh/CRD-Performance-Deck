{{-- The Exclusive Lead Tracker's "Texts sent" strip, the same on each of its screens (SmsTextsStrip::for): a red card
     when the CRA's phone can't send; the ring of texts sent on the day picked (first texts / follow-ups / AI replies)
     with the daily limit; the three kinds as tinted tiles; what's happening right now (queue, failed, replies); the
     sending controls on today; and, for supervisors, the same figures By CRA. Needs $strip.
     Colours are Tailwind arbitrary classes so the generated dark theme picks them up. --}}
@php
    ['bar' => $sendBar, 'figures' => $fig, 'isToday' => $stripToday, 'day' => $stripDay, 'byCra' => $stripByCra] = $strip;
    $barCra = $sendBar['cra'];
    $barCounts = $sendBar['counts'];
    $canSend = $barCounts['toSend'] - $barCounts['queued'];
    $viewAll = auth()->user()->can('sms_reminders.view_all');
    $craParam = $viewAll ? $barCra->id : null;
    $schedule = \App\Support\SmsSettings::scheduleFor($barCra);
    $nowWindow = \App\Support\SmsSettings::currentWindow(\App\Support\SmsSettings::now(), $barCra);
    $cap = \App\Support\SmsSettings::dailyCap();
    $ofSent = fn (int $part) => $fig['sent'] > 0 ? round($part / $fig['sent'] * 100) : 0;
    $ordinal = fn (int $n) => $n.match ($n) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
    // The ring: each kind's arc out of the texts sent (circumference of r = 54), with a small gap between arcs.
    $circle = 2 * M_PI * 54;
    $arcs = [];
    $offset = 0.0;
    foreach ([['first', '#ffc21a'], ['followUps', '#14b8a6'], ['ai', '#8b5cf6']] as [$part, $colour]) {
        if ($fig['sent'] > 0 && $fig[$part] > 0) {
            $length = $fig[$part] / $fig['sent'] * $circle;
            $arcs[] = ['colour' => $colour, 'dash' => max(0.5, $length - 1.6), 'offset' => $offset];
            $offset += $length;
        }
    }
    $overLimit = $fig['sent'] - $fig['limit'];
    $followUpNote = $fig['followUpsByNumber'] ? collect($fig['followUpsByNumber'])->map(fn ($count, $number) => $ordinal($number).' '.number_format($count))->implode(' · ') : 'none yet';
    $alert = match (true) {
        ! $sendBar['enabled'] => ['SMS Reminders is off', 'The list is built every morning, but no texts go out.', 'sms_reminders.manage', 'settings.sms-reminders.index', 'Open SMS settings'],
        ! $sendBar['linked'] => [$barCra->displayName()."'s phone has no link", 'Set the phone link in Settings → Call Recordings so texts can go out.', 'call_recordings.manage', 'settings.call-recordings.index', 'Open Call Recordings'],
        ! $sendBar['phoneReady'] => [$barCra->displayName()."'s phone isn't ready for texts", 'Nothing goes out from it until it sends a test text and is marked ready.', 'sms_reminders.manage', 'settings.sms-reminders.index', 'Open SMS settings'],
        default => null,
    };
    $phoneLabel = fn (array $phone) => match ($phone['state']) {
        'unlinked' => 'No phone link', 'not_ready' => 'Not marked ready',
        'failing' => 'Not confirming since '.$phone['since']->format($phone['since']->isToday() ? 'g:i A' : 'M j, g:i A'),
        default => 'Confirming',
    };
    $rightNowIcon = 'grid size-8 shrink-0 place-items-center rounded-[10px]';
    $textsUrl = fn (?string $status) => route('sms-reminders.index', array_filter(['status' => $status, 'cra' => $craParam, 'date' => $stripToday ? null : $stripDay->toDateString()]));
@endphp
<div class="mb-3 flex flex-col gap-3">
    @if ($alert)
        <div role="alert" class="flex flex-wrap items-center gap-3 rounded-2xl border border-[#fecaca] bg-[#fff1f0] px-3.5 py-2.5">
            <span class="grid size-[34px] shrink-0 place-items-center rounded-[10px] bg-[#fee2e2]"><svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 7v5M12 16h.01"/></svg></span>
            <div class="min-w-0 flex-[1_1_300px]">
                <p class="text-sm font-bold text-[#991b1b]">{{ $alert[0] }}</p>
                <p class="text-xs text-[#7f1d1d]">{{ $alert[1] }}</p>
            </div>
            @can($alert[2])
                <a href="{{ route($alert[3]) }}" class="rounded-xl bg-ink px-4 py-2 text-[0.8125rem] font-semibold text-white hover:bg-black">{{ $alert[4] }}</a>
            @endcan
        </div>
    @endif

    <section aria-label="Texts sent" class="overflow-hidden rounded-2xl border border-line bg-white">
        <div class="flex flex-wrap">
            {{-- The ring: texts sent by kind, and the daily limit --}}
            <div class="flex flex-[1_1_270px] items-center gap-[18px] border-line px-5 py-[18px] min-[1040px]:border-r">
                <div class="relative size-[118px] shrink-0">
                    <svg width="118" height="118" viewBox="0 0 140 140" role="img"
                         aria-label="{{ number_format($fig['sent']) }} texts sent: {{ number_format($fig['first']) }} first texts, {{ number_format($fig['followUps']) }} follow-ups, {{ number_format($fig['ai']) }} AI replies">
                        <circle cx="70" cy="70" r="54" fill="none" stroke="#efefec" stroke-width="18"/>
                        @foreach ($arcs as $arc)
                            <circle cx="70" cy="70" r="54" fill="none" stroke="{{ $arc['colour'] }}" stroke-width="18"
                                    stroke-dasharray="{{ round($arc['dash'], 1) }} {{ round($circle, 1) }}" stroke-dashoffset="{{ round(-$arc['offset'], 1) }}" transform="rotate(-90 70 70)"/>
                        @endforeach
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="font-display text-3xl leading-none font-extrabold tabular-nums">{{ number_format($fig['sent']) }}</span>
                        <span class="text-xs font-semibold text-muted">texts sent</span>
                        @unless ($stripToday)
                            <span class="text-[0.6875rem] text-muted">on {{ $stripDay->format('M j') }}</span>
                        @endunless
                    </div>
                </div>
                <div class="flex flex-col gap-1.5">
                    <p class="text-xs font-semibold text-muted">Daily limit</p>
                    <p class="font-display text-xl font-extrabold tabular-nums">{{ number_format($fig['limit']) }}</p>
                    @if ($overLimit > 0)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-[#ffedd5] px-2.5 py-[3px] text-xs font-bold whitespace-nowrap text-[#9a3412]">
                            <svg class="size-[13px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>{{ number_format($overLimit) }} over limit</span>
                    @else
                        <span class="inline-flex items-center rounded-full bg-[#effcf9] px-2.5 py-[3px] text-xs font-bold whitespace-nowrap text-[#0f766e]">{{ number_format(-$overLimit) }} left</span>
                    @endif
                </div>
            </div>

            {{-- What went out: each kind as a tinted tile, opening its list --}}
            <div class="flex flex-[2_1_480px] flex-col gap-2.5 border-line px-5 py-[18px] min-[1040px]:border-r">
                <p class="text-xs font-semibold text-muted">What went out {{ $stripToday ? 'today' : 'on '.$stripDay->format('M j') }}</p>
                <div class="flex flex-wrap gap-2.5">
                    <a href="{{ $textsUrl('sent') }}" class="flex-[1_1_140px] rounded-[14px] bg-[#fffaeb] px-3.5 py-3 hover:brightness-[.98]">
                        <p class="flex items-center gap-[7px] text-xs font-semibold"><span class="size-[9px] rounded-full" style="background-color: #ffc21a" aria-hidden="true"></span>First texts</p>
                        <p class="mt-1 font-display text-2xl font-extrabold tabular-nums">{{ number_format($fig['first']) }}</p>
                        <p class="text-xs text-muted">new customers · {{ $ofSent($fig['first']) }}%</p>
                    </a>
                    <a href="{{ $textsUrl('sent') }}" class="flex-[1_1_140px] rounded-[14px] bg-[#effcf9] px-3.5 py-3 hover:brightness-[.98]">
                        <p class="flex items-center gap-[7px] text-xs font-semibold"><span class="size-[9px] rounded-full bg-[#14b8a6]" aria-hidden="true"></span>Follow-ups</p>
                        <p class="mt-1 font-display text-2xl font-extrabold tabular-nums">{{ number_format($fig['followUps']) }}</p>
                        <p class="text-xs text-muted">{{ $followUpNote }} · {{ $ofSent($fig['followUps']) }}%</p>
                    </a>
                    <a href="{{ route('sms-reminders.conversations.index', array_filter(['cra' => $craParam, 'filter' => 'ai'])) }}" class="flex-[1_1_140px] rounded-[14px] bg-[#f6f3ff] px-3.5 py-3 hover:brightness-[.98]">
                        <p class="flex items-center gap-[7px] text-xs font-semibold"><span class="size-[9px] rounded-full bg-[#8b5cf6]" aria-hidden="true"></span>AI replies</p>
                        <p class="mt-1 font-display text-2xl font-extrabold tabular-nums">{{ number_format($fig['ai']) }}</p>
                        <p class="text-xs text-muted">answers to customers</p>
                    </a>
                </div>
            </div>

            {{-- Right now: the queue, failed texts and replies waiting --}}
            <div class="flex flex-[1_1_280px] flex-col gap-3 px-5 py-[18px]">
                <p class="text-xs font-semibold text-muted">{{ $stripToday ? 'Right now' : 'That day' }}</p>
                <a href="{{ $textsUrl('send') }}" class="flex items-center gap-2.5">
                    <span class="{{ $rightNowIcon }} bg-[#e0f2fe]"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="#0369a1" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                    <span><span class="block text-sm font-bold tabular-nums">{{ $stripToday ? number_format($fig['queue']).' in the queue' : 'Queue: today only' }}</span>
                        <span class="block text-xs text-muted">{{ ! $stripToday ? '—' : ($fig['queue'] && $fig['goOutBy'] ? 'go out by '.$fig['goOutBy'] : 'nothing waiting') }}</span></span>
                </a>
                <a href="{{ $textsUrl('failed') }}" class="flex items-center gap-2.5">
                    <span @class([$rightNowIcon, 'bg-[#fee2e2]' => $fig['failed'] > 0, 'bg-[#f1f1ef]' => ! $fig['failed']])><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="{{ $fig['failed'] > 0 ? '#b91c1c' : '#8a8a84' }}" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></span>
                    <span><span @class(['block text-sm font-bold tabular-nums', 'text-[#b91c1c]' => $fig['failed'] > 0])>{{ number_format($fig['failed']) }} failed</span>
                        <span class="block text-xs text-muted">phone didn't confirm</span></span>
                </a>
                <div class="flex items-center gap-2.5">
                    <span class="{{ $rightNowIcon }} bg-[#ffedd5]"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="#c2410c" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg></span>
                    <span class="flex-1"><span class="block text-sm font-bold tabular-nums">{{ number_format($fig['repliesIn']) }} {{ \Illuminate\Support\Str::plural('reply', $fig['repliesIn']) }} {{ $stripToday ? 'today' : 'in' }}</span>
                        <span class="block text-xs text-muted">{{ $stripToday ? number_format($fig['needAnswer']).' still need an answer' : 'customers who replied' }}</span></span>
                    <a href="{{ route('sms-reminders.conversations.index', array_filter(['cra' => $craParam, 'day' => $stripToday ? null : $stripDay->toDateString()])) }}"
                       class="rounded-lg bg-ink px-3 py-1.5 text-xs font-semibold text-white hover:bg-black">{{ $stripToday ? 'Answer' : 'Open' }}</a>
                </div>
            </div>
        </div>

        @if ($stripToday)
            {{-- Sending: automatic sending, the windows, the limit, Stop and Send now --}}
            <div class="flex flex-wrap items-center gap-x-[18px] gap-y-2.5 border-t border-line bg-[#fafaf9] px-5 py-2.5">
                <form method="POST" action="{{ route('sms-reminders.auto-send') }}" class="flex items-center gap-2.5">
                    @csrf @method('PUT')
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <input type="hidden" name="on" value="{{ $barCra->sms_auto_send ? 0 : 1 }}">
                    <button type="submit" role="switch" aria-checked="{{ $barCra->sms_auto_send ? 'true' : 'false' }}" aria-label="Send automatically every day"
                            @class(['flex h-6 w-[42px] shrink-0 rounded-full p-[3px] transition', 'justify-end bg-[#14b8a6]' => $barCra->sms_auto_send, 'bg-line' => ! $barCra->sms_auto_send])>
                        <span class="size-[18px] rounded-full bg-white shadow-[0_1px_2px_rgba(0,0,0,.25)]"></span>
                    </button>
                    <span><span class="block text-[0.8125rem] font-semibold">Auto sending · {{ $barCra->sms_auto_send ? 'On' : 'Off' }}</span>
                        <span class="block text-xs text-muted">{{ $barCra->sms_auto_send ? 'Sends by itself '.\App\Support\SmsSettings::scheduleLabel($barCra) : 'CRA sends with Send now' }}</span></span>
                </form>
                <span class="h-[30px] w-px bg-line" aria-hidden="true"></span>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-semibold text-muted">Sending {{ \Illuminate\Support\Str::plural('window', count($schedule['all_windows'])) }}</span>
                    @foreach ($schedule['all_windows'] as $index => $window)
                        @php($windowOn = ! in_array($index, $schedule['windows_off'], true))
                        @php($isNow = $windowOn && $nowWindow && $nowWindow['from'] === $window['from'] && $nowWindow['until'] === $window['until'])
                        @php($chip = 'rounded-lg px-3 py-1 text-xs whitespace-nowrap tabular-nums '.($isNow ? 'bg-[#ffc21a] font-bold text-[#111]' : ($windowOn ? 'border border-line bg-white font-semibold' : 'border border-line bg-white font-semibold text-[#8a8a84] line-through')))
                        @if (count($schedule['all_windows']) > 1)
                            <form method="POST" action="{{ route('sms-reminders.window') }}">
                                @csrf @method('PUT')
                                <input type="hidden" name="cra" value="{{ $barCra->id }}">
                                <input type="hidden" name="window" value="{{ $index }}">
                                <input type="hidden" name="on" value="{{ $windowOn ? 0 : 1 }}">
                                <button type="submit" aria-pressed="{{ $windowOn ? 'true' : 'false' }}" title="{{ $windowOn ? 'On: turn this window off, all the texts go out in the other one' : 'Off: turn this window on' }}"
                                        class="{{ $chip }} hover:brightness-95">{{ \App\Support\SmsSettings::windowsLabel([$window]) }}{{ $isNow ? ' · now' : '' }}</button>
                            </form>
                        @else
                            <span class="{{ $chip }}">{{ \App\Support\SmsSettings::windowsLabel([$window]) }}{{ $isNow ? ' · now' : '' }}</span>
                        @endif
                    @endforeach
                    <a href="{{ route('sms-reminders.schedule.index', $viewAll ? ['cra' => $barCra->id] : []) }}" title="Change the schedule" aria-label="Change the texting schedule"
                       class="grid size-8 place-items-center rounded-lg text-muted hover:bg-white hover:text-ink">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path stroke-linecap="round" d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4 7 17M17 7l1.4-1.4"/></svg>
                    </a>
                </div>
                <span class="flex-[1_1_10px]"></span>
                <form method="POST" action="{{ route('sms-reminders.daily-limit') }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <label class="flex items-center gap-2" title="Most texts this phone sends a day, up to {{ $cap }}">
                        <span class="text-xs font-semibold text-muted">CRA limit</span>
                        <input type="number" name="daily_limit" min="1" max="{{ $cap }}" value="{{ \App\Support\SmsSettings::ownDailyLimit($barCra) }}" placeholder="{{ $cap }}" onchange="this.form.submit()"
                               class="h-9 w-[72px] rounded-lg border border-line bg-white px-2 text-sm font-semibold tabular-nums focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">
                    </label>
                </form>
                @if ($barCounts['queued'])
                    <form method="POST" action="{{ route('sms-reminders.stop') }}">
                        @csrf
                        <input type="hidden" name="cra" value="{{ $barCra->id }}">
                        <button type="submit" class="h-9 rounded-xl border border-coral/50 bg-coral/10 px-3.5 text-xs font-semibold text-coral-700 hover:bg-coral/20">Stop {{ number_format($barCounts['queued']) }} queued</button>
                    </form>
                @endif
                {{-- Send now: how many, top of the list first --}}
                <form method="POST" action="{{ route('sms-reminders.send-now') }}" class="flex items-center overflow-hidden rounded-xl border border-ink">
                    @csrf
                    <input type="hidden" name="cra" value="{{ $barCra->id }}">
                    <label class="sr-only" for="strip-send-limit">Texts to send now</label>
                    <input id="strip-send-limit" type="number" name="limit" min="1" max="{{ max(1, $canSend) }}" value="{{ $canSend ?: '' }}" required @disabled(! $canSend)
                           class="h-9 w-[72px] border-0 bg-white px-3 text-sm font-bold tabular-nums focus:ring-0 focus:outline-none">
                    <button type="submit" @disabled(! $sendBar['enabled'] || ! $canSend || ! $sendBar['phoneReady'])
                            class="flex h-9 items-center gap-[7px] bg-ink px-3.5 text-[0.8125rem] font-semibold text-white transition hover:bg-black disabled:cursor-not-allowed disabled:opacity-50"
                            title="Texts from {{ $barCra->displayName() }}'s phone, top of the list first">
                        <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>
                        Send now
                    </button>
                </form>
            </div>
        @endif

        @if ($stripByCra)
            {{-- Supervisors: every exclusive CRA's texts, and whose phone isn't confirming --}}
            <details class="group border-t border-line">
                <summary class="flex cursor-pointer list-none items-center gap-2 px-5 py-2.5 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                    <svg class="size-3.5 transition group-open:rotate-90" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                    By CRA <span class="text-xs font-normal text-muted">phones, sent and queue per CRA</span>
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
</div>
