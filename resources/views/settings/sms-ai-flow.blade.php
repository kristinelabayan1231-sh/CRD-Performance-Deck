{{-- Settings → SMS Reminders → AI conversation flow: the AI's flow as a node canvas. Click a step to edit it in the
     drawer; + on a follow-up line adds a follow-up; Order format, Delivery days, History and Publish open dialogs.
     Every save goes to the draft (SmsAiFlowSettings); Publish makes it live. --}}
@php
    use App\Support\SmsAiFlowCanvas;
    use App\Support\SmsAiFlowSettings;
    use App\Support\SmsAiSettings;
    use App\Models\SmsAiFlow;

    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-[0.8125rem] focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $btn = 'inline-flex h-[34px] items-center gap-1.5 rounded-lg border border-[#d9d9d6] bg-white px-3 text-[0.8125rem] font-semibold whitespace-nowrap text-ink hover:border-ink';
    $btnDark = 'inline-flex h-[34px] items-center gap-1.5 rounded-lg border border-ink bg-ink px-3 text-[0.8125rem] font-semibold whitespace-nowrap text-white hover:bg-black';
    $pillBase = 'inline-flex h-[30px] items-center gap-1.5 rounded-full border px-3 text-xs font-semibold';
    $pill = $pillBase.' border-line bg-white';
    $texts = $flow['texts'];
    $defaultTexts = $defaults['texts'];
    $baseVars = ['{first_name}', '{cra_name}'];
    $textVars = ['same_as_last' => ['{last_order}'], 'thanks_reason' => ['{date}'], 'later' => ['{date}'], 'which_promo' => ['{choices}', '{numbers}']];
    $quiet = $flow['quiet'];
    $kinds = [
        'sms' => ['Send SMS', 'bg-brand-500 text-ink', '<path d="M4 5h16v11H9l-5 4z"/>'],
        'end' => ['End', 'bg-[#ede9fe] text-[#5b21b6]', '<path d="M5 21V4h11l-2 4 2 4H5"/>'],
        'if' => ['If / else', 'bg-[#ccfbf1] text-teal-700', '<path d="M6 3v6a6 6 0 006 6h6M15 12l3 3-3 3M6 21v-6"/>'],
        'goto' => ['Go to', 'bg-canvas text-ink', '<path d="M4 12h12M12 6l6 6-6 6"/>'],
        'trigger' => ['Trigger · schedule', 'bg-ink text-brand-500', '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>'],
        'ai' => ['Trigger · AI', 'bg-ink text-brand-500', '<path d="M12 3l2.2 5.8L20 11l-5.8 2.2L12 19l-2.2-5.8L4 11l5.8-2.2z"/>'],
    ];
    $lockIcon = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" role="img" aria-label="Set in code"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg>';

    // What each step's drawer edits.
    $drawers = [
        'router' => ['kind' => 'ai', 'title' => 'Customer replies', 'type' => 'router'],
        'ifpromo' => ['kind' => 'if', 'title' => 'Promos in effect?', 'type' => 'promo_rules'],
        'a1' => ['kind' => 'sms', 'title' => 'Promo message', 'type' => 'text', 'keys' => ['which_promo'],
            'lock' => 'Each CRA writes her own Promo message and promos on her Templates. Here: the one question when a plain “yes” comes to 2 or more promos.'],
        'b1' => ['kind' => 'sms', 'title' => 'Same as last order?', 'type' => 'text', 'keys' => ['same_as_last']],
        'c1' => ['kind' => 'sms', 'title' => 'Final order request', 'type' => 'format'],
        'y1' => ['kind' => 'sms', 'title' => 'Thank you', 'type' => 'text', 'keys' => ['confirmed']],
        'y2' => ['kind' => 'end', 'title' => 'Ready to order', 'type' => 'locked', 'lock' => 'The order is saved as a draft (Confirmed by customer, free shipping) for the CRA’s call.'],
        'ifchange' => ['kind' => 'if', 'title' => 'First change?', 'type' => 'changes'],
        'ch1' => ['kind' => 'goto', 'title' => 'Go to: Final order request', 'type' => 'locked', 'lock' => 'Sends the Final order request again with the change (new amount, promo or address), then waits for their YES.'],
        'ch2' => ['kind' => 'sms', 'title' => 'Hand to the CRA', 'type' => 'text', 'keys' => ['hand_over']],
        'ch3' => ['kind' => 'end', 'title' => 'The CRA', 'type' => 'locked', 'lock' => 'The AI stops answering this customer; the CRA calls.'],
        'd1' => ['kind' => 'sms', 'title' => 'Ask why', 'type' => 'text', 'keys' => ['ask_why']],
        'd3' => ['kind' => 'sms', 'title' => 'Thanks for the reason', 'type' => 'text', 'keys' => ['thanks_reason'], 'lock' => 'Their reason is saved to Reasons.'],
        'd4' => ['kind' => 'end', 'title' => 'Follow up again', 'type' => 'days', 'days' => 'no'],
        'e1' => ['kind' => 'sms', 'title' => 'Later', 'type' => 'text', 'keys' => ['later', 'will_text', 'already_ordered'],
            'lock' => '“May stock pa” gets no text: follow-ups stay on day 3 (with promo), 7 and 14 unless they name a day. “They’ll text us” still gets its follow-up; the text just doesn’t say when.'],
        'e2' => ['kind' => 'end', 'title' => 'Follow up again', 'type' => 'days', 'days' => 'later'],
        'f1' => ['kind' => 'sms', 'title' => 'Ask why they stopped', 'type' => 'text', 'keys' => ['stop_ask'],
            'lock' => 'Texts stop at once, before this goes out. You can change the words, not the 1) 2) 3) choices.'],
        'f3' => ['kind' => 'end', 'title' => 'Opted out', 'type' => 'locked', 'lock' => 'STOP is always opted out. Only “1) May stock pa” puts them back on follow-ups, in 3 days.'],
        'g1' => ['kind' => 'sms', 'title' => 'Sorry text', 'type' => 'text', 'keys' => ['wrong_number']],
        'g2' => ['kind' => 'end', 'title' => 'Opted out', 'type' => 'locked', 'lock' => 'A wrong number is always opted out.'],
        'h1' => ['kind' => 'sms', 'title' => 'Hand to the CRA', 'type' => 'text', 'keys' => ['hand_over_other'],
            'lock' => 'Feedback, complaints, questions and vague replies get no text. This text goes only to customers who ask for a call.'],
        'h2' => ['kind' => 'end', 'title' => 'The CRA', 'type' => 'locked', 'lock' => 'The AI never answers product questions, prices or complaints.'],
        't2' => ['kind' => 'trigger', 'title' => 'Nudge, every day', 'type' => 'nudge'],
        'i2' => ['kind' => 'sms', 'title' => 'Nudge', 'type' => 'text', 'keys' => ['yes_nudge']],
        'i3' => ['kind' => 'end', 'title' => 'Ready to order', 'type' => 'locked', 'lock' => 'They stay on Ready to order for the CRA’s call.'],
    ];
    foreach (SmsAiFlowSettings::QUIET_PATHS as $stage => $pathLabel) {
        foreach (SmsAiFlowSettings::quietTexts($stage, $flow) as $index => $text) {
            $drawers["q.{$stage}.{$index}"] = ['kind' => 'sms', 'title' => 'Follow-up '.($index + 1), 'sub' => $pathLabel, 'type' => 'quiet', 'stage' => $stage, 'index' => $index, 'text' => $text];
        }
        $drawers["qend.{$stage}"] = ['kind' => 'end', 'title' => 'Still quiet after the follow-ups', 'sub' => $pathLabel, 'type' => 'quiet_end'];
    }
    $firstWait = $quiet['first_after_minutes'] % 60 === 0 ? [$quiet['first_after_minutes'] / 60, 'hours'] : [$quiet['first_after_minutes'], 'minutes'];
    $openStep = request('step');
    $formatDefaults = ['confirmation' => $defaults['confirmation'], 'texts' => \Illuminate\Support\Arr::only($defaultTexts, ['total_promo', 'total_no_promo', 'delivery_days'])];
@endphp

<x-layouts.app title="AI conversation flow">
    <div class="flex flex-col gap-3" data-ai-flow data-open-step="{{ $openStep }}" data-open-dialog="{{ request('open') }}"
         data-sample="{{ json_encode(SmsAiFlowCanvas::SAMPLE) }}">
        <nav aria-label="Breadcrumb" class="text-[0.78rem] text-muted">
            <a href="{{ route('settings.sms-reminders.index') }}" class="hover:text-ink">Settings</a> ›
            <a href="{{ route('settings.sms-reminders.index') }}" class="hover:text-ink">SMS Reminders</a> ›
            <b class="text-ink">AI conversation flow</b>
        </nav>
        <header>
            <h1 class="text-[1.625rem] font-extrabold tracking-tight">AI conversation flow</h1>
            <p class="mt-1 max-w-[52rem] text-[0.8125rem] leading-relaxed text-muted">The automation the AI runs after a customer replies. Click any step to edit its text, timing or where it leads; + on a follow-up line adds a follow-up. Steps with a lock are set in code. Changes stay in a draft until you publish.</p>
        </header>

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <section aria-label="Flow" class="relative overflow-hidden rounded-[10.5px] border border-line bg-white">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2.5">
                <span @class([$pillBase, 'border-ink bg-ink text-white' => $trackers['exclusive'], 'border-line bg-white text-muted' => ! $trackers['exclusive']])>Exclusive Lead Tracker{{ $trackers['exclusive'] ? '' : ' · AI off' }}</span>
                <span @class([$pillBase, 'border-ink bg-ink text-white' => $trackers['segmentation'], 'border-line bg-white text-muted' => ! $trackers['segmentation']])>Segmentation{{ $trackers['segmentation'] ? '' : ' · AI off' }}</span>
                @if ($hasDraft)
                    <span class="{{ $pillBase }} border-brand-200 bg-brand-50">Draft · {{ count($changes) }} {{ \Illuminate\Support\Str::plural('change', count($changes)) }} not live</span>
                @else
                    <span class="{{ $pill }}"><span class="relative inline-block h-4 w-7 rounded-full bg-teal"><span class="absolute top-0.5 left-3.5 size-3 rounded-full bg-white"></span></span>Live{{ $versions->first() ? ' · version '.$versions->first()->number : ' · defaults' }}</span>
                @endif
                <span class="flex-1"></span>
                <button type="button" class="{{ $btn }} w-[34px] justify-center px-0 text-base" aria-label="Zoom out" data-flow-zoom="-1">−</button>
                <span class="min-w-11 text-center text-[0.78rem] font-bold" data-flow-zoom-label>80%</span>
                <button type="button" class="{{ $btn }} w-[34px] justify-center px-0 text-base" aria-label="Zoom in" data-flow-zoom="1">+</button>
                <button type="button" class="{{ $btn }}" data-flow-zoom="0">Fit</button>
                <button type="button" class="{{ $btn }}" data-flow-dialog="flow-format">Order format</button>
                <button type="button" class="{{ $btn }}" data-flow-dialog="flow-days">Delivery days</button>
                @can('sms_ai.simulate')
                    <a class="{{ $btn }}" href="{{ route('sms-reminders.simulation.index') }}">Test in Simulation</a>
                @endcan
                <button type="button" class="{{ $btn }}" data-flow-dialog="flow-history">History</button>
                <button type="button" class="{{ $btnDark }}" data-flow-dialog="flow-publish" @disabled(! $hasDraft)>Publish</button>
            </div>

            {{-- The canvas --}}
            <div class="ai-flow-board relative h-[1080px] overflow-auto" data-flow-board>
                <div class="relative" data-flow-sizer data-width="{{ $canvas->width }}" data-height="{{ $canvas->height }}">
                    <div class="absolute top-0 left-0 origin-top-left" style="width:{{ $canvas->width }}px;height:{{ $canvas->height }}px" data-flow-zoomed>
                        <svg width="{{ $canvas->width }}" height="{{ $canvas->height }}" viewBox="0 0 {{ $canvas->width }} {{ $canvas->height }}" aria-hidden="true" class="absolute top-0 left-0">
                            @foreach ($canvas->paths as $path)
                                <path d="{{ $path['d'] }}" fill="none" stroke="#b9b8b3" stroke-width="1.6" @if ($path['dashed']) stroke-dasharray="5 4" @endif />
                            @endforeach
                        </svg>

                        <button type="button" class="ai-flow-node ai-flow-router" data-flow-node="router"
                                style="left:{{ SmsAiFlowCanvas::ROUTER_X }}px;top:{{ $canvas->routerTop }}px;width:{{ SmsAiFlowCanvas::ROUTER_W }}px;height:{{ $canvas->routerHeight }}px">
                            <span class="flex items-center gap-2.5 px-2.5">
                                <span class="ai-flow-tile {{ $kinds['ai'][1] }}"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">{!! $kinds['ai'][2] !!}</svg></span>
                                <span class="flex min-w-0 flex-col gap-px"><span class="ai-flow-kind">Trigger · AI</span><span class="ai-flow-title">Customer replies</span><span class="ai-flow-sub">AI reads what they mean</span></span>
                            </span>
                            @foreach ($canvas->outs as $out)
                                <span class="ai-flow-out" style="top:{{ $out['y'] }}px">
                                    @if ($out['key'])
                                        <span @class(['relative inline-block h-4 w-7 flex-none rounded-full', 'bg-ink' => $out['on'], 'bg-[#d9d9d6]' => ! $out['on']])><span class="absolute top-0.5 size-3 rounded-full bg-white" style="left:{{ $out['on'] ? 14 : 2 }}px"></span></span>
                                    @else
                                        <span class="text-muted">{!! $lockIcon !!}</span>
                                    @endif
                                    <span class="flex-1">{{ $out['label'] }}</span>
                                    <span class="ai-flow-port" style="right:-6px"></span>
                                </span>
                            @endforeach
                        </button>

                        @foreach ($canvas->nodes as $node)
                            <button type="button" @class(['ai-flow-node', 'bg-[#fbfaff]' => $node['kind'] === 'end']) data-flow-node="{{ $node['id'] }}"
                                    style="left:{{ $node['x'] }}px;top:{{ $node['y'] }}px;width:{{ $node['width'] }}px;height:{{ SmsAiFlowCanvas::NODE_H }}px">
                                <span class="ai-flow-port" style="left:-5px"></span>
                                <span class="ai-flow-tile {{ $kinds[$node['kind']][1] }}"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">{!! $kinds[$node['kind']][2] !!}</svg></span>
                                <span class="flex min-w-0 flex-1 flex-col gap-px">
                                    <span class="ai-flow-kind">{{ $kinds[$node['kind']][0] }} @if ($node['lock']){!! $lockIcon !!}@endif</span>
                                    <span class="ai-flow-title">{{ $node['title'] }}</span>
                                    <span class="ai-flow-sub">{{ $node['sub'] }}</span>
                                </span>
                                @if ($node['kind'] !== 'end')<span class="ai-flow-port" style="right:-5px"></span>@endif
                            </button>
                        @endforeach

                        @foreach ($canvas->labels as $edgeLabel)
                            <span class="ai-flow-label" style="left:{{ $edgeLabel['x'] }}px;top:{{ $edgeLabel['y'] }}px">{{ $edgeLabel['text'] }}</span>
                        @endforeach
                        @foreach ($canvas->plus as $plus)
                            <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.update') }}" class="absolute" style="left:{{ $plus['x'] - 11 }}px;top:{{ $plus['y'] - 11 }}px">
                                @csrf @method('PUT')
                                <input type="hidden" name="part" value="quiet_add"><input type="hidden" name="stage" value="{{ $plus['stage'] }}">
                                <button type="submit" class="ai-flow-plus" aria-label="Add a follow-up: {{ SmsAiFlowSettings::QUIET_PATHS[$plus['stage']] }}" title="Add a follow-up">+</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- One drawer per step --}}
            @foreach ($drawers as $id => $drawer)
                <aside aria-label="Edit step: {{ $drawer['title'] }}" data-flow-drawer="{{ $id }}" hidden
                       class="absolute top-[66px] right-3.5 flex max-h-[1060px] w-[360px] flex-col gap-3 overflow-auto rounded-[14px] border border-[#dcdbd7] bg-white p-4 shadow-[0_18px_40px_rgba(0,0,0,.16)]">
                    <div class="flex items-center gap-2">
                        <span class="ai-flow-tile size-[26px]! {{ $kinds[$drawer['kind']][1] }}"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">{!! $kinds[$drawer['kind']][2] !!}</svg></span>
                        <span class="flex-1 text-[0.6875rem] font-bold tracking-wider text-muted uppercase">{{ $kinds[$drawer['kind']][0] }}{{ isset($drawer['sub']) ? ' · '.$drawer['sub'] : '' }}</span>
                        <button type="button" class="{{ $btn }} size-7! justify-center px-0!" aria-label="Close" data-flow-close>×</button>
                    </div>
                    <h2 class="text-lg font-extrabold tracking-tight">{{ $drawer['title'] }}</h2>
                    @isset($drawer['lock'])
                        <div class="flex gap-2 rounded-lg bg-canvas px-3 py-2.5 text-[0.78rem] leading-snug"><span class="mt-0.5 flex-none">{!! $lockIcon !!}</span><span>{{ $drawer['lock'] }}</span></div>
                    @endisset

                    <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.update') }}" class="flex flex-col gap-3" data-flow-form>
                        @csrf @method('PUT')
                        <input type="hidden" name="step" value="{{ $id }}">

                        @switch($drawer['type'])
                            @case('text')
                                <input type="hidden" name="part" value="texts">
                                @foreach ($drawer['keys'] as $key)
                                    @include('settings._ai-flow-text', ['name' => "texts[{$key}]", 'value' => old("texts.{$key}", $texts[$key]), 'default' => $defaultTexts[$key],
                                        'label' => count($drawer['keys']) > 1 ? SmsAiFlowSettings::TEXTS[$key] : 'Message', 'vars' => [...$baseVars, ...($textVars[$key] ?? [])]])
                                @endforeach
                                @break

                            @case('quiet')
                                <input type="hidden" name="part" value="quiet_text">
                                <input type="hidden" name="stage" value="{{ $drawer['stage'] }}"><input type="hidden" name="index" value="{{ $drawer['index'] }}">
                                <div class="grid gap-1.5">
                                    <b class="text-[0.8125rem]">{{ $drawer['index'] === 0 ? 'Send it when there’s no reply after' : 'Send it the next day, from' }}</b>
                                    @if ($drawer['index'] === 0)
                                        <div class="flex gap-2">
                                            <label class="sr-only" for="wait-{{ $id }}">Wait</label>
                                            <input id="wait-{{ $id }}" type="number" name="wait" min="1" max="600" value="{{ $firstWait[0] }}" class="{{ $control }} w-20">
                                            <label class="sr-only" for="unit-{{ $id }}">Unit</label>
                                            <select id="unit-{{ $id }}" name="unit" class="{{ $control }} flex-1">
                                                <option value="minutes" @selected($firstWait[1] === 'minutes')>minutes</option>
                                                <option value="hours" @selected($firstWait[1] === 'hours')>hours</option>
                                            </select>
                                        </div>
                                        <span class="text-xs text-muted">From the AI’s last text, on every path. Counted only {{ SmsAiSettings::timeLabel(SmsAiSettings::hours()['from']) }}–{{ SmsAiSettings::timeLabel(SmsAiSettings::hours()['until']) }}. A reply at any time stops the follow-ups.</span>
                                    @else
                                        <label class="sr-only" for="later-{{ $id }}">Time</label>
                                        <input id="later-{{ $id }}" type="time" name="later_at" value="{{ $quiet['later_at'] }}" class="{{ $control }} w-36">
                                        <span class="text-xs text-muted">Follow-up 2 and 3 go out on a later day than the one before, from this hour (every path).</span>
                                    @endif
                                </div>
                                @include('settings._ai-flow-text', ['name' => 'body', 'value' => $drawer['text'], 'default' => $defaults['quiet']['paths'][$drawer['stage']][$drawer['index']] ?? $drawer['text'], 'label' => 'Message', 'vars' => $baseVars])
                                <div class="grid gap-1 rounded-lg border border-line p-2.5 text-xs">
                                    <b class="text-[0.8125rem]">Follow-ups on this path</b>
                                    @foreach (SmsAiFlowSettings::quietTexts($drawer['stage'], $flow) as $n => $other)
                                        <span @class(['flex gap-2', 'font-semibold' => $n === $drawer['index']])><span class="w-4">{{ $n + 1 }}</span><span class="flex-1 truncate">{{ $n === 0 ? SmsAiFlowSettings::minutesLabel($quiet['first_after_minutes']).' after the AI’s text' : 'Next day, '.SmsAiSettings::timeLabel($quiet['later_at']) }}</span></span>
                                    @endforeach
                                    <span class="text-muted">Then: {{ SmsAiFlowSettings::endLabel($quiet) }}, at the 10:05 PM check.</span>
                                </div>
                                @break

                            @case('quiet_end')
                                <input type="hidden" name="part" value="quiet_end">
                                <fieldset class="grid gap-1.5">
                                    <legend class="mb-1 text-[0.8125rem] font-bold">The customer goes to</legend>
                                    @foreach (SmsAiFlowSettings::QUIET_ENDS as $value => $endLabel)
                                        <label class="flex items-center gap-2 rounded-lg border border-line px-2.5 py-2 text-[0.8125rem] has-checked:border-ink has-checked:bg-brand-50 has-checked:font-semibold">
                                            <input type="radio" name="end" value="{{ $value }}" @checked($quiet['end'] === $value) class="accent-brand-600">{{ $endLabel }}
                                        </label>
                                    @endforeach
                                </fieldset>
                                <label class="flex items-center gap-2 text-[0.8125rem]"><input type="number" name="end_days" min="1" max="60" value="{{ $quiet['end_days'] }}" class="{{ $control }} w-16"> days (Follow up again)</label>
                                <label class="grid gap-1.5 text-[0.8125rem] font-bold">Note shown to the CRA
                                    <input name="end_note" maxlength="120" required value="{{ $quiet['end_note'] }}" class="{{ $control }} font-normal">
                                </label>
                                <span class="text-xs text-muted">When: the 10:05 PM check, after the last follow-up (or 2 quiet days). Same for every path.</span>
                                @break

                            @case('router')
                                <input type="hidden" name="part" value="replies">
                                <div class="flex flex-col">
                                    <b class="pb-1 text-[0.8125rem]">The AI answers on its own</b>
                                    @foreach (SmsAiFlowSettings::REPLIES as $key => [$replyLabel])
                                        <label class="flex items-center gap-2 border-t border-[#f0efed] py-1.5 text-[0.8125rem]">
                                            <input type="hidden" name="replies[{{ $key }}]" value="0">
                                            <input type="checkbox" name="replies[{{ $key }}]" value="1" @checked($flow['replies'][$key]) class="size-4 accent-brand-600">
                                            <span class="flex-1">{{ $replyLabel }}</span>
                                        </label>
                                    @endforeach
                                    @foreach (['STOP', 'Wrong number', 'Question / unclear'] as $fixed)
                                        <span class="flex items-center gap-2 border-t border-[#f0efed] py-1.5 text-[0.8125rem] text-muted"><span class="w-4 text-center">{!! $lockIcon !!}</span><span class="flex-1">{{ $fixed }}</span><span class="text-[0.7rem]">always</span></span>
                                    @endforeach
                                    <span class="pt-1.5 text-xs text-muted">Off: the reply waits for the CRA, nothing is sent. The website switches in Settings → SMS Reminders still apply on top.</span>
                                </div>
                                @break

                            @case('promo_rules')
                                <input type="hidden" name="part" value="promo_rules">
                                <p class="text-[0.8125rem] leading-snug">Yes path when the CRA has a promo on for their product <b>and</b> these hold. No: “Same as last order?”.</p>
                                <label class="flex items-center gap-2 text-[0.8125rem]">Match
                                    <select name="match" class="{{ $control }}"><option value="all" @selected($flow['promo_rules']['match'] === 'all')>all (AND)</option><option value="any" @selected($flow['promo_rules']['match'] === 'any')>any (OR)</option></select>
                                </label>
                                <div class="grid gap-2" data-flow-rules>
                                    @foreach ($flow['promo_rules']['rules'] as $rule)
                                        @include('settings._ai-flow-rule', ['rule' => $rule])
                                    @endforeach
                                </div>
                                <template data-flow-rule-template>@include('settings._ai-flow-rule', ['rule' => ['field' => 'area', 'op' => 'is', 'value' => '']])</template>
                                <button type="button" class="{{ $btn }} self-start" data-flow-rule-add>+ Add a condition</button>
                                <span class="text-xs text-muted">Conditions you can use: {{ collect(SmsAiFlowSettings::CONDITIONS)->pluck(0)->join(', ') }}. New kinds are added by the developer; combining them is yours.</span>
                                @break

                            @case('changes')
                                <input type="hidden" name="part" value="changes">
                                <p class="text-[0.8125rem] leading-snug">How many times they changed the order since the Final order request. Yes: sent again with the change. No: to the CRA.</p>
                                <label class="flex items-center gap-2 text-[0.8125rem]"><input type="number" name="changes" min="0" max="5" value="{{ $flow['changes'] }}" class="{{ $control }} w-16"> change(s) the AI takes, then the CRA</label>
                                @break

                            @case('days')
                                <input type="hidden" name="part" value="follow_up_days"><input type="hidden" name="kind" value="{{ $drawer['days'] }}">
                                <label class="flex items-center gap-2 text-[0.8125rem]">Next follow-up in <input type="number" name="days" min="1" max="60" value="{{ $flow['follow_up_days'][$drawer['days']] }}" class="{{ $control }} w-16"> days, when they gave no date</label>
                                @break

                            @case('nudge')
                                <input type="hidden" name="part" value="nudge">
                                <label class="flex items-center gap-2 text-[0.8125rem]"><input type="hidden" name="on" value="0"><input type="checkbox" name="on" value="1" @checked($flow['nudge']['on']) class="size-4 accent-brand-600"> Send the nudge</label>
                                <label class="flex items-center gap-2 text-[0.8125rem]">Every day from <input type="time" name="at" value="{{ $flow['nudge']['at'] }}" class="{{ $control }} w-32"></label>
                                <span class="text-xs text-muted">Customers who said YES yesterday, still have no order, and the CRA hasn’t texted. One nudge each.</span>
                                @break

                            @case('format')
                                <input type="hidden" name="part" value="texts">
                                <p class="text-[0.8125rem] leading-snug">Filled in by the system: name, address, landmark and number from their last Pancake order; Total Bill = promo price (FREE SHIPPING) or the line for no promo; delivery days by province. Sent once, never repeated.</p>
                                <pre class="rounded-lg bg-canvas p-2.5 font-sans text-xs leading-snug whitespace-pre-wrap">{{ SmsAiFlowSettings::confirmationTemplate($flow['confirmation']) }}</pre>
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" class="{{ $btnDark }}" data-flow-dialog="flow-format">Edit the format</button>
                                    <button type="button" class="{{ $btn }}" data-flow-dialog="flow-days">Delivery days</button>
                                </div>
                                @break

                            @default
                        @endswitch

                        @if (! in_array($drawer['type'], ['locked', 'format'], true))
                            <div class="flex flex-wrap gap-2">
                                <button type="submit" class="{{ $btnDark }}">Save step</button>
                                @if (in_array($drawer['type'], ['text', 'quiet'], true))
                                    <button type="button" class="{{ $btn }}" data-flow-reset>Reset to default</button>
                                @endif
                            </div>
                        @endif
                    </form>
                    @if ($drawer['type'] === 'quiet')
                        <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.update') }}" data-flow-confirm="Delete Follow-up {{ $drawer['index'] + 1 }}? The next one moves up.">
                            @csrf @method('PUT')
                            <input type="hidden" name="part" value="quiet_delete"><input type="hidden" name="stage" value="{{ $drawer['stage'] }}"><input type="hidden" name="index" value="{{ $drawer['index'] }}">
                            <button type="submit" class="{{ $btn }} text-coral-700">Delete follow-up</button>
                        </form>
                    @endif
                    <span class="text-[0.72rem] leading-snug text-muted">Changes stay in the draft until Publish. Customers already in a step finish the old way.</span>
                </aside>
            @endforeach
        </section>

        <section aria-label="What can be changed" class="flex flex-wrap gap-3.5">
            <div class="flex flex-[1_1_420px] flex-col gap-2 rounded-[10.5px] border border-line bg-white px-4 py-3.5">
                <b class="text-sm">Supervisors change here</b>
                <ul class="list-disc pl-[18px] text-[0.8125rem] leading-relaxed">
                    <li>Every message ({first_name}, {cra_name}, {last_order}, {date}…) and the Final order request format</li>
                    <li>Delivery days per area, and which provinces are in each</li>
                    <li>Follow-ups on a quiet path (up to 3), their timing, and where the path ends</li>
                    <li>Which replies the AI answers on its own, how many order changes it takes, conditions on promos</li>
                </ul>
            </div>
            <div class="flex flex-[1_1_420px] flex-col gap-2 rounded-[10.5px] border border-line bg-white px-4 py-3.5">
                <b class="text-sm">Set in code (ask the developer)</b>
                <ul class="list-disc pl-[18px] text-[0.8125rem] leading-relaxed">
                    <li>How the AI reads a reply, and new kinds of steps or conditions</li>
                    <li>STOP and wrong number always stop texts; product questions always go to the CRA</li>
                    <li>Sending hours ({{ SmsAiSettings::timeLabel(SmsAiSettings::hours()['from']) }}–{{ SmsAiSettings::timeLabel(SmsAiSettings::hours()['until']) }}), pacing and limits; promos stay on each CRA’s Templates</li>
                </ul>
            </div>
        </section>
    </div>

    {{-- Order format --}}
    @php($dialogClass = 'm-auto max-h-[90dvh] w-[min(60rem,calc(100%-2rem))] overflow-auto rounded-xl p-0 shadow-2xl backdrop:bg-ink/40')
    <dialog id="flow-format" aria-labelledby="flow-format-title" class="{{ $dialogClass }}">
        <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.update') }}" class="grid gap-4 p-5 md:grid-cols-[1fr_20rem]" data-flow-format data-flow-form>
            @csrf @method('PUT')
            <input type="hidden" name="part" value="format"><input type="hidden" name="step" value="c1">
            <div class="flex flex-col gap-3">
                <div class="flex items-center gap-2"><h2 id="flow-format-title" class="flex-1 text-lg font-extrabold">Final order request format</h2></div>
                <label class="grid gap-1 text-[0.8125rem] font-bold">Title line <input name="title" maxlength="60" value="{{ $flow['confirmation']['title'] }}" data-fmt="title" class="{{ $control }} font-normal"></label>
                <div class="grid gap-1.5">
                    <b class="text-[0.8125rem]">Lines <span class="font-normal text-muted">(switch off to hide, arrows to move)</span></b>
                    <div class="grid gap-1.5" data-fmt-lines>
                        @foreach ($flow['confirmation']['lines'] as $line)
                            @include('settings._ai-flow-line', ['line' => $line])
                        @endforeach
                    </div>
                    <template data-fmt-line-template>@include('settings._ai-flow-line', ['line' => ['key' => 'custom', 'label' => 'Payment', 'on' => true, 'text' => 'Cash on delivery']])</template>
                    <button type="button" class="{{ $btn }} self-start" data-fmt-add>+ Add a line</button>
                </div>
                <label class="grid gap-1 text-[0.8125rem] font-bold">Total Bill when it’s a promo <span class="font-normal text-muted">{amount} = promo price</span>
                    <input name="texts[total_promo]" maxlength="120" required value="{{ $texts['total_promo'] }}" data-fmt="total_promo" class="{{ $control }} font-normal"></label>
                <label class="grid gap-1 text-[0.8125rem] font-bold">Total Bill when it isn’t a promo
                    <input name="texts[total_no_promo]" maxlength="160" required value="{{ $texts['total_no_promo'] }}" data-fmt="total_no_promo" class="{{ $control }} font-normal"></label>
                <div class="grid gap-1 text-[0.8125rem] font-bold">Delivery days line
                    <div class="flex items-center gap-2 font-normal">
                        <input type="hidden" name="delivery_on" value="0">
                        <label class="flex items-center gap-1.5"><input type="checkbox" name="delivery_on" value="1" @checked($flow['confirmation']['delivery_on']) data-fmt="delivery_on" class="size-4 accent-brand-600"><span class="sr-only">Show</span></label>
                        <label class="sr-only" for="fmt-delivery-label">Label</label>
                        <input id="fmt-delivery-label" name="delivery_label" maxlength="40" required value="{{ $flow['confirmation']['delivery_label'] }}" data-fmt="delivery_label" class="{{ $control }} w-36">
                        <label class="sr-only" for="fmt-delivery-text">Text</label>
                        <input id="fmt-delivery-text" name="texts[delivery_days]" maxlength="120" required value="{{ $texts['delivery_days'] }}" data-fmt="delivery_days" class="{{ $control }} flex-1">
                    </div>
                </div>
                <label class="grid gap-1 text-[0.8125rem] font-bold">Last line <input name="closing" maxlength="200" value="{{ $flow['confirmation']['closing'] }}" data-fmt="closing" class="{{ $control }} font-normal"></label>
                <span class="text-xs text-muted">Name, address, landmark, number and order come from their last Pancake order and their pick. You choose which show, their labels and order.</span>
            </div>
            <div class="flex flex-col gap-2">
                <div class="flex items-center justify-between"><span class="text-[0.6875rem] font-bold tracking-wider text-muted uppercase">Preview</span>
                    <button type="button" class="{{ $btn }} size-7! justify-center px-0!" aria-label="Close" data-flow-dialog-close>×</button></div>
                <div class="flex flex-wrap gap-1" role="group" aria-label="Preview as">
                    <button type="button" class="{{ $pill }} aria-pressed:bg-ink aria-pressed:text-white" aria-pressed="true" data-fmt-promo="1">Promo</button>
                    <button type="button" class="{{ $pill }} aria-pressed:bg-ink aria-pressed:text-white" aria-pressed="false" data-fmt-promo="0">Not a promo</button>
                </div>
                <div class="flex flex-wrap gap-1" role="group" aria-label="Area">
                    @foreach ($flow['areas'] as $area)
                        <button type="button" class="{{ $pill }} aria-pressed:bg-ink aria-pressed:text-white" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" data-fmt-area="{{ $area['min'] }}-{{ $area['max'] }}">{{ $area['label'] }}</button>
                    @endforeach
                </div>
                <div class="flex flex-col rounded-xl bg-canvas p-2.5"><span class="self-end rounded-2xl bg-[#e3e2df] px-3 py-2 text-[0.8125rem] leading-snug whitespace-pre-line" data-fmt-preview></span></div>
                <span class="text-xs font-semibold" data-fmt-count></span>
                <div class="mt-auto flex flex-wrap gap-2">
                    <button type="submit" class="{{ $btnDark }}">Save format</button>
                    <button type="button" class="{{ $btn }}" data-fmt-reset data-default="{{ json_encode($formatDefaults) }}">Reset to default</button>
                </div>
            </div>
        </form>
    </dialog>

    {{-- Delivery days --}}
    <dialog id="flow-days" aria-labelledby="flow-days-title" class="{{ $dialogClass }}">
        <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.update') }}" class="flex flex-col gap-3 p-5" data-flow-days data-flow-form>
            @csrf @method('PUT')
            <input type="hidden" name="part" value="areas"><input type="hidden" name="step" value="c1">
            <div class="flex items-center gap-2"><h2 id="flow-days-title" class="flex-1 text-lg font-extrabold">Delivery days</h2>
                <button type="button" class="{{ $btn }} size-7! justify-center px-0!" aria-label="Close" data-flow-dialog-close>×</button></div>
            <p class="text-[0.8125rem] text-muted">Used in the Final order request. The AI reads the province of their address and shows that area’s days.</p>
            <datalist id="flow-provinces">@foreach ($provinces as $province)<option value="{{ \Illuminate\Support\Str::title($province) }}"></option>@endforeach</datalist>
            <div class="overflow-x-auto rounded-lg border border-line">
                <table class="w-full min-w-[40rem] text-[0.8125rem]">
                    <thead class="bg-canvas/50 text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase"><tr><th class="px-3 py-2">Area</th><th class="px-3 py-2">Minimum</th><th class="px-3 py-2">Maximum</th><th class="px-3 py-2">Provinces</th><th class="px-3 py-2"><span class="sr-only">Remove</span></th></tr></thead>
                    <tbody class="divide-y divide-line" data-days-rows>
                        @foreach ($flow['areas'] as $area)
                            @include('settings._ai-flow-area', ['area' => $area])
                        @endforeach
                    </tbody>
                    <tbody>
                        <tr class="border-t border-line">
                            <th scope="row" class="px-3 py-2 text-left font-semibold">No province on the address</th>
                            <td class="px-3 py-2"><input type="number" name="unknown_min" min="1" max="60" value="{{ $flow['unknown_days'][0] }}" aria-label="Minimum days" class="{{ $control }} w-16"></td>
                            <td class="px-3 py-2"><input type="number" name="unknown_max" min="1" max="60" value="{{ $flow['unknown_days'][1] }}" aria-label="Maximum days" class="{{ $control }} w-16"></td>
                            <td class="px-3 py-2 text-muted" colspan="2">Fallback</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <template data-days-template>@include('settings._ai-flow-area', ['area' => ['key' => '', 'label' => '', 'min' => 3, 'max' => 5, 'provinces' => []]])</template>
            <button type="button" class="{{ $btn }} self-start" data-days-add>+ Add an area (e.g. Palawan, islands)</button>
            <span class="text-xs text-muted">A province can be in one area only: adding it to one takes it out of the other.</span>
            <div class="flex flex-wrap gap-2"><button type="submit" class="{{ $btnDark }}">Save delivery days</button></div>
        </form>
    </dialog>

    {{-- Publish --}}
    <dialog id="flow-publish" aria-labelledby="flow-publish-title" class="{{ $dialogClass }} w-[min(40rem,calc(100%-2rem))]!">
        <div class="flex flex-col gap-3 p-5">
            <div class="flex items-center gap-2"><h2 id="flow-publish-title" class="flex-1 text-lg font-extrabold">Publish {{ count($changes) }} {{ \Illuminate\Support\Str::plural('change', count($changes)) }}</h2>
                <button type="button" class="{{ $btn }} size-7! justify-center px-0!" aria-label="Close" data-flow-dialog-close>×</button></div>
            <ul class="grid gap-1 rounded-lg border border-line p-3 text-[0.8125rem]">
                @forelse ($changes as $change)
                    <li>{{ $change }}</li>
                @empty
                    <li class="text-muted">The draft is the same as the live flow.</li>
                @endforelse
            </ul>
            <ul class="grid gap-1 text-[0.8125rem]">
                @foreach ($checks as $check)
                    <li @class(['flex gap-2', 'text-teal-700' => $check['ok'], 'text-coral-700 font-semibold' => ! $check['ok']])><span>{{ $check['ok'] ? '✓' : '!' }}</span>{{ $check['label'] }}</li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.publish') }}" class="flex flex-col gap-3">
                @csrf
                <label class="grid gap-1 text-[0.8125rem] font-bold">What changed (for the team)
                    <input name="note" maxlength="250" placeholder="e.g. Shorter follow-up, Mindanao delivery is faster now" class="{{ $control }} font-normal"></label>
                <div class="flex flex-wrap gap-2">
                    @can('sms_ai.simulate')
                        <a class="{{ $btn }}" href="{{ route('sms-reminders.simulation.index') }}">Test in Simulation first</a>
                    @endcan
                    <button type="button" class="{{ $btn }}" data-flow-dialog-close>Keep as draft</button>
                    <button type="submit" class="{{ $btnDark }}" @disabled(! $hasDraft)>Publish to all CRAs</button>
                </div>
            </form>
            <span class="text-xs text-muted">Customers already in a step finish the old way; new replies use the new flow. Simulation follows the draft for supervisors.</span>
            @if ($hasDraft)
                <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.discard') }}" data-flow-confirm="Discard the draft? The live flow stays as it is.">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-xs font-semibold text-coral-700 underline">Discard the draft</button>
                </form>
            @endif
        </div>
    </dialog>

    {{-- History --}}
    <dialog id="flow-history" aria-labelledby="flow-history-title" class="{{ $dialogClass }} w-[min(36rem,calc(100%-2rem))]!">
        <div class="flex flex-col gap-3 p-5">
            <div class="flex items-center gap-2"><h2 id="flow-history-title" class="flex-1 text-lg font-extrabold">Version history</h2>
                <button type="button" class="{{ $btn }} size-7! justify-center px-0!" aria-label="Close" data-flow-dialog-close>×</button></div>
            <ul class="divide-y divide-line rounded-lg border border-line">
                @if ($draftRow)
                    <li class="flex items-center gap-3 px-3 py-2.5 text-[0.8125rem]"><span class="flex-1"><b>Draft</b> · {{ $draftRow->updated_at->timezone(config('segmentation.timezone'))->format('M j, g:i A') }}<span class="block text-xs text-muted">{{ count($changes) }} {{ \Illuminate\Support\Str::plural('change', count($changes)) }} not published · {{ $draftRow->user?->displayName() ?? '—' }}</span></span></li>
                @endif
                @forelse ($versions as $version)
                    <li class="flex items-center gap-3 px-3 py-2.5 text-[0.8125rem]">
                        <span class="flex-1"><b>Version {{ $version->number }}</b> · {{ $version->published_at->timezone(config('segmentation.timezone'))->format('M j, g:i A') }}
                            <span class="block text-xs text-muted">{{ $version->note ?: 'No note' }} · {{ $version->user?->displayName() ?? '—' }}</span></span>
                        @if ($loop->first)
                            <span class="rounded-full bg-teal/15 px-2 py-0.5 text-xs font-semibold text-teal-700">Live</span>
                        @else
                            <form method="POST" action="{{ route('settings.sms-reminders.ai-flow.restore', $version) }}">@csrf<button type="submit" class="{{ $btn }} h-8!">Restore</button></form>
                        @endif
                    </li>
                @empty
                    <li class="px-3 py-2.5 text-[0.8125rem] text-muted">Nothing published yet: the AI uses the flow set in code.</li>
                @endforelse
            </ul>
            <span class="text-xs text-muted">Restore puts an old version in the draft; publish it to go live.</span>
        </div>
    </dialog>
</x-layouts.app>
